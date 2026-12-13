<?php

declare(strict_types=1);

use Chronicle\Anchoring\CheckpointAnchorer;
use Chronicle\Anchoring\NullAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Events\VerificationPassed;
use Chronicle\Facades\Chronicle;
use Chronicle\Lifecycle\LegalHold;
use Chronicle\Support\CanonicalPayloadSerializer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/*
 * A resume after a failed run walks the whole stream until that passes, which
 * a pruned stream never can: one failed run left --resume failing for good
 * (#326). It now verifies what is left of it.
 */

beforeEach(function () {
    $this->useEloquentDriver();
    Queue::fake();
});

/** Entries in a stream, one per subject given, and a checkpoint over them. */
function resumableSegment(array $subjects = ['s', 's', 's', 's'], string $stream = 'default'): Checkpoint
{
    foreach ($subjects as $subject) {
        recordInStream($stream, subject: $subject);
    }

    return app(CheckpointCreator::class)->create($stream);
}

function entriesOf(string $stream = 'default'): Builder
{
    return DB::table('chronicle_entries')->where('stream', $stream);
}

/** Sequences 1-12 with checkpoints at 4, 8 and 12, 1-6 pruned, and a failed full run. */
function prunedWithFailedRun(): void
{
    foreach (range(1, 3) as $ignored) {
        resumableSegment();
    }

    entriesOf()->where('sequence', '<=', 6)->delete();
    test()->artisan('chronicle:verify')->assertExitCode(1);
}

it('resumes on a pruned ledger after a failed run', function () {
    prunedWithFailedRun();

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('A verification failed since the last full pass, and entries before sequence 7 are gone; verifying what is left from sequence 8, the first entry the chain binds.')
        ->expectsOutputToContain('Records checked: 5')
        ->assertSuccessful();

    expect(Chronicle::lastVerification()?->isPassed())->toBeTrue()
        ->and(Chronicle::lastVerification()?->verified_count)->toBe(5)
        ->and(Chronicle::lastVerification()?->mode)->toBe('resume')
        ->and(Chronicle::lastVerification()?->last_checkpoint_id)->not->toBeNull();

    // An ordinary resume again, from the newest checkpoint.
    recordInStream('default');

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutputToContain('Records checked: 1')
        ->assertSuccessful();
});

it('reports the sequences the chain binds as verified, not the first one left', function () {
    prunedWithFailedRun();
    Event::fake([VerificationPassed::class]);

    $this->artisan('chronicle:verify', ['--resume' => true])->assertSuccessful();

    Event::assertDispatched(fn (VerificationPassed $event) => $event->fromSequence === 8 && $event->toSequence === 12);
});

it('fails when nothing the chain binds is left, though the one entry left is forged to match its hash', function () {
    foreach (range(1, 3) as $ignored) {
        resumableSegment();
    }

    entriesOf()->where('sequence', '<=', 11)->delete();
    $this->artisan('chronicle:verify')->assertExitCode(1);

    // As a forger would: the entry and its payload hash changed to match.
    $payload = json_decode((string) entriesOf()->where('sequence', 12)->value('payload'), true);
    $payload['action'] = 'forged.action';
    entriesOf()->where('sequence', 12)->update([
        'payload' => json_encode($payload),
        'action' => 'forged.action',
        'payload_hash' => hash('sha256', app(CanonicalPayloadSerializer::class)->serialize($payload)),
    ]);

    $this->artisan('chronicle:verify', ['--resume' => true])->assertExitCode(1);

    expect(Chronicle::lastVerification()?->isPassed())->toBeFalse();
});

it('still fails on a changed entry in what is left', function (int $sequence) {
    prunedWithFailedRun();
    $id = entriesOf()->where('sequence', $sequence)->value('id');
    entriesOf()->where('sequence', $sequence)->update(['payload_hash' => str_repeat('0', 64)]);

    foreach ([1, 2] as $ignored) {
        $this->artisan('chronicle:verify', ['--resume' => true])
            ->expectsOutput('Record: '.$id)
            ->assertExitCode(1);
    }

    expect(Chronicle::lastVerification()?->isPassed())->toBeFalse();
})->with(['the first one left' => 7, 'the head of the oldest checkpoint left' => 8, 'a later one' => 10, 'the last one' => 12]);

it('fails when the entries before the oldest checkpoint left do not lead to it', function () {
    prunedWithFailedRun();
    entriesOf()->where('sequence', 8)->update(['chain_hash' => str_repeat('a', 64)]);

    $this->artisan('chronicle:verify', ['--resume' => true])->assertExitCode(1);
});

it('fails when an entry is missing from what is left', function (int $missing) {
    prunedWithFailedRun();
    entriesOf()->where('sequence', $missing)->delete();

    $this->artisan('chronicle:verify', ['--resume' => true])->assertExitCode(1);
})->with([8, 9, 10]);

it('fails when an entry is missing from a ledger that was not pruned', function () {
    foreach (range(1, 3) as $ignored) {
        resumableSegment();
    }

    entriesOf()->where('sequence', 6)->delete();
    $this->artisan('chronicle:verify')->assertExitCode(1);

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('A verification failed since the last full pass; running full verification.')
        ->assertExitCode(1);
});

it('keeps failing when no checkpoint is left to verify against', function () {
    resumableSegment();
    recordInStream('default');
    recordInStream('default');
    entriesOf()->where('sequence', '<=', 5)->delete();
    $this->artisan('chronicle:verify')->assertExitCode(1);

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('A verification failed since the last full pass; running full verification.')
        ->assertExitCode(1);
});

it('fails when the signature of the oldest checkpoint left is not valid', function () {
    prunedWithFailedRun();
    $checkpoint = entriesOf()->where('sequence', 8)->value('checkpoint_id');
    DB::table('chronicle_checkpoints')->where('id', $checkpoint)->update(['signature' => base64_encode(str_repeat('0', 64))]);

    $this->artisan('chronicle:verify', ['--resume' => true])->assertExitCode(1);
});

it('resumes past the gaps that entries under a legal hold leave', function (array $subjects, bool $released) {
    $hold = LegalHold::place('stdClass', 'held', stream: 'default');
    resumableSegment($subjects);
    resumableSegment();

    $this->travel(40)->days();
    resumableSegment();
    $this->artisan('chronicle:prune', ['--older-than' => 30, '--force' => true])->assertSuccessful();
    $this->artisan('chronicle:verify')->assertExitCode(1);

    if ($released) {
        $hold->update(['released_at' => now()]);
    }

    // The held entries are read, but nothing ties them to the chain: only
    // 10-12 count, after 9, the first entry after the gap.
    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutputToContain('Records checked: 3')
        ->assertSuccessful();

    // The held entries are read as well.
    entriesOf()->where('subject_id', 'held')->limit(1)->update(['payload_hash' => str_repeat('0', 64)]);
    $this->artisan('chronicle:verify')->assertExitCode(1);
    $this->artisan('chronicle:verify', ['--resume' => true])->assertExitCode(1);
})->with([
    'in the middle' => [['s', 'held', 'held', 's']],
    'the first entry' => [['held', 's', 'held', 's']],
    'the head of a checkpoint' => [['s', 'held', 's', 'held']],
])->with(['hold in place' => false, 'hold released' => true]);

it('does not take a missing entry for pruned because a held one comes before it', function () {
    LegalHold::place('stdClass', 'held');
    resumableSegment(['s', 's', 'held', 's']);
    resumableSegment();
    entriesOf()->where('sequence', 4)->delete();
    $this->artisan('chronicle:verify')->assertExitCode(1);

    $this->artisan('chronicle:verify', ['--resume' => true])->assertExitCode(1);
});

it('does not count a hold on another stream', function () {
    LegalHold::place('stdClass', 'held', stream: 'tenant:1');
    resumableSegment(['held', 'held', 's', 's']);
    resumableSegment();
    entriesOf()->where('sequence', 3)->delete();
    $this->artisan('chronicle:verify')->assertExitCode(1);

    $this->artisan('chronicle:verify', ['--resume' => true])->assertExitCode(1);
});

it('resumes each pruned stream on its own', function () {
    foreach (['tenant:1', 'tenant:2'] as $stream) {
        resumableSegment(stream: $stream);
        resumableSegment(stream: $stream);
    }

    entriesOf('tenant:1')->where('sequence', '<=', 4)->delete();
    $this->artisan('chronicle:verify', ['--all-streams' => true])->assertExitCode(1);

    $this->artisan('chronicle:verify', ['--all-streams' => true, '--resume' => true])->assertSuccessful();

    expect(Chronicle::lastVerification('tenant:1')?->verified_count)->toBe(3);
});

it('still checks the anchors it owes on a pruned ledger', function () {
    config([
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => ['null' => ['provider' => NullAnchor::class]],
    ]);
    $first = resumableSegment();
    $unanchored = resumableSegment();
    app(CheckpointAnchorer::class)->anchor($first, 'null');

    $this->artisan('chronicle:verify', ['--anchors' => true])->assertExitCode(1);
    entriesOf()->where('sequence', '<=', 2)->delete();

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('An anchor check failed since the last full pass; checking the anchors as well.')
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);

    app(CheckpointAnchorer::class)->anchor($unanchored, 'null');

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutputToContain('Records checked: 5')
        ->expectsOutputToContain('Anchors verified: 1')
        ->assertSuccessful();
});

it('says nothing can be verified when only the oldest entry is left, without calling it a violation', function () {
    resumableSegment();
    entriesOf()->where('sequence', '<=', 3)->delete();
    $this->artisan('chronicle:verify')->assertExitCode(1);

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('A verification failed since the last full pass, and entries before sequence 4 are gone. Nothing after sequence 4 is left, and nothing the chain binds can be verified before the next entry is recorded.')
        ->doesntExpectOutput('Integrity violation detected.')
        ->assertExitCode(1);

    expect(Chronicle::lastVerification()?->isPassed())->toBeFalse();

    recordInStream('default');

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutputToContain('Records checked: 1')
        ->assertSuccessful();
});
