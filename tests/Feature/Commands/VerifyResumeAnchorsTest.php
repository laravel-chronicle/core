<?php

declare(strict_types=1);

use Chronicle\Anchoring\AnchorManager;
use Chronicle\Anchoring\CheckpointAnchorer;
use Chronicle\Anchoring\NullAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Verification\VerificationRun;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * `--resume` used to return before the anchor check: `--resume --anchors`
 * skipped the anchors without a word, and a resume after a failed anchor
 * check recorded a pass with the anchors never looked at again (#306).
 */

beforeEach(function () {
    $this->useEloquentDriver();
    config([
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => ['null' => ['provider' => NullAnchor::class]],
    ]);
    // Anchoring is driven explicitly; keep create() from anchoring the
    // checkpoints these tests leave unanchored.
    Queue::fake();
});

/**
 * Two entries and a checkpoint over them, anchored or left without an anchor.
 */
function resumeSegment(bool $anchored = true, string $stream = 'default'): Checkpoint
{
    foreach ([1, 2] as $i) {
        Chronicle::stream($stream)->record()->actor(ref('a'))->action("resume.$i")->subject(ref('s'))->commit();
    }

    $checkpoint = app(CheckpointCreator::class)->create($stream);

    if ($anchored) {
        app(CheckpointAnchorer::class)->anchor($checkpoint, 'null');
    }

    return $checkpoint;
}

it('checks the anchors on a resume with --anchors', function () {
    resumeSegment();
    $this->artisan('chronicle:verify')->assertSuccessful();

    $unanchored = resumeSegment(anchored: false);

    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])
        ->expectsOutputToContain('Records checked: 2')
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);

    $last = Chronicle::lastVerification();

    expect($last?->isPassed())->toBeFalse()
        ->and($last?->mode)->toBe('anchors')
        ->and($last?->failure_code)->toBe('anchor_invalid')
        ->and($last?->failure_id)->toBe($unanchored->id);
});

it('passes a resume with --anchors when the anchors are valid', function () {
    resumeSegment();
    $this->artisan('chronicle:verify')->assertSuccessful();

    resumeSegment();

    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])
        ->expectsOutputToContain('Records checked: 2')
        ->expectsOutputToContain('Anchors verified: 2')
        ->assertSuccessful();

    expect(Chronicle::lastVerification()?->mode)->toBe('resume')
        ->and(Chronicle::lastVerification()?->isPassed())->toBeTrue();
});

it('checks the anchors of the part the resume read, from the checkpoint it continued from', function () {
    resumeSegment(anchored: false);
    resumeSegment();
    $this->artisan('chronicle:verify')->assertSuccessful();

    resumeSegment();

    // The first checkpoint has no anchor, and lies before the resume point.
    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])
        ->expectsOutputToContain('Anchors verified: 2')
        ->assertSuccessful();
});

it('checks every anchor when a resume with --anchors walks the whole stream', function () {
    resumeSegment(anchored: false);
    resumeSegment();

    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])
        ->expectsOutput('Resume found no previous run; running full verification.')
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);
});

it('does not check the anchors on a resume without --anchors when none failed', function () {
    resumeSegment();
    $this->artisan('chronicle:verify')->assertSuccessful();

    resumeSegment(anchored: false);

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->doesntExpectOutput('Anchor verification failed.')
        ->assertSuccessful();
});

it('holds a failed anchor check on resume until the anchors verify again', function () {
    resumeSegment();
    $unanchored = resumeSegment(anchored: false);

    $this->artisan('chronicle:verify', ['--anchors' => true])->assertExitCode(1);

    expect(Chronicle::lastVerification()?->mode)->toBe('anchors');

    // The entries are fine: the walk alone would pass and leave a pass as the
    // last verification, with the anchors unread.
    foreach ([1, 2] as $ignored) {
        $this->artisan('chronicle:verify', ['--resume' => true])
            ->expectsOutput('A verification failed since the last full pass; running full verification.')
            ->expectsOutput('An anchor check failed since the last full pass; checking the anchors as well.')
            ->expectsOutputToContain('Entries checked: 4')
            ->expectsOutput('Anchor verification failed.')
            ->assertExitCode(1);

        $last = Chronicle::lastVerification();

        expect($last?->isPassed())->toBeFalse()
            ->and($last?->mode)->toBe('anchors')
            ->and($last?->failure_id)->toBe($unanchored->id);
    }

    app(CheckpointAnchorer::class)->anchor($unanchored, 'null');

    // The owed check starts at the checkpoint the failed one stopped at.
    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('An anchor check failed since the last full pass; checking the anchors as well.')
        ->expectsOutputToContain('Anchors verified: 1')
        ->assertSuccessful();

    expect(Chronicle::lastVerification()?->isPassed())->toBeTrue()
        ->and(Chronicle::lastVerification()?->mode)->toBe('full');

    // Cleared: the next resume is an ordinary one again.
    resumeSegment(anchored: false);

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->doesntExpectOutput('An anchor check failed since the last full pass; checking the anchors as well.')
        ->expectsOutputToContain('Records checked: 2')
        ->assertSuccessful();
});

it('still owes the anchor check when another failure came after it', function () {
    resumeSegment();
    resumeSegment(anchored: false);

    $this->artisan('chronicle:verify', ['--anchors' => true])->assertExitCode(1);

    $entry = Entry::query()->inStream('default')->where('sequence', 1)->firstOrFail();
    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => str_repeat('0', 64)]);

    $this->artisan('chronicle:verify')->assertExitCode(1);

    expect(Chronicle::lastVerification()?->mode)->toBe('full');

    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => $entry->payload_hash]);

    // The entries verify again; the anchors that failed before still do not.
    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutputToContain('Entries checked: 4')
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);

    expect(Chronicle::lastVerification()?->mode)->toBe('anchors');
});

it('does not check the anchors on resume after a failure that was not an anchor check', function () {
    resumeSegment();
    resumeSegment(anchored: false);

    $entry = Entry::query()->inStream('default')->where('sequence', 1)->firstOrFail();
    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => str_repeat('0', 64)]);

    $this->artisan('chronicle:verify')->assertExitCode(1);

    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => $entry->payload_hash]);

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('A verification failed since the last full pass; running full verification.')
        ->doesntExpectOutput('An anchor check failed since the last full pass; checking the anchors as well.')
        ->assertSuccessful();
});

it('leaves the failed anchor check of another stream out of a resume', function () {
    resumeSegment(stream: 'tenant:1');
    resumeSegment(anchored: false, stream: 'tenant:2');

    $this->artisan('chronicle:verify', ['--all-streams' => true, '--anchors' => true])->assertExitCode(1);

    expect(VerificationRun::anchorFailuresSinceFullPass('tenant:1'))->toBe([])
        ->and(VerificationRun::anchorFailuresSinceFullPass('tenant:2'))->toHaveCount(1);

    resumeSegment(anchored: false, stream: 'tenant:1');

    $this->artisan('chronicle:verify', ['--resume' => true, '--stream' => 'tenant:1'])
        ->expectsOutputToContain('Records checked: 2')
        ->assertSuccessful();

    // With --all-streams each stream decides for itself.
    $this->artisan('chronicle:verify', ['--resume' => true, '--all-streams' => true])
        ->expectsOutputToContain('1 of 2 stream(s) failed verification: tenant:2')
        ->assertExitCode(1);
});

it('records the pass of the walk only once the anchor check has finished', function () {
    resumeSegment();

    $this->artisan('chronicle:verify', ['--anchors' => true])->assertSuccessful();

    expect(VerificationRun::query()->sole()->mode)->toBe('full')
        ->and(VerificationRun::query()->sole()->isPassed())->toBeTrue()
        ->and(VerificationRun::query()->sole()->last_checkpoint_id)->not->toBeNull();

    resumeSegment(anchored: false);

    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])->assertExitCode(1);

    // The walk passed and the check failed: both are on record, the failure last.
    $runs = VerificationRun::query()->latestFirst()->get();

    expect($runs)->toHaveCount(3)
        ->and($runs[0]->mode)->toBe('anchors')
        ->and($runs[0]->isPassed())->toBeFalse()
        ->and($runs[1]->mode)->toBe('resume')
        ->and($runs[1]->isPassed())->toBeTrue();
});

it('keeps a failed anchor check owed when the next check throws', function () {
    resumeSegment();
    $bad = resumeSegment();

    // An anchor that no longer matches its checkpoint.
    DB::table('chronicle_checkpoint_anchors')->where('checkpoint_id', $bad->id)->update(['proof' => str_repeat('0', 64)]);

    $this->artisan('chronicle:verify', ['--anchors' => true])->assertExitCode(1);

    $runs = VerificationRun::query()->count();

    // The provider is gone from the config: the walk passes, the check throws.
    config(['chronicle.anchoring.providers' => []]);
    app()->forgetInstance(AnchorManager::class);

    expect(fn () => $this->artisan('chronicle:verify', ['--resume' => true])->run())
        ->toThrow(InvalidArgumentException::class, 'Unknown Chronicle anchor provider');

    // Nothing was recorded: not the pass of the walk either.
    expect(VerificationRun::query()->count())->toBe($runs)
        ->and(Chronicle::lastVerification()?->mode)->toBe('anchors')
        ->and(Chronicle::lastVerification()?->isPassed())->toBeFalse();

    config(['chronicle.anchoring.providers' => ['null' => ['provider' => NullAnchor::class]]]);
    app()->forgetInstance(AnchorManager::class);

    // The provider is back, the anchor is as bad as it was.
    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('An anchor check failed since the last full pass; checking the anchors as well.')
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);

    expect(Chronicle::lastVerification()?->failure_id)->toBe($bad->id);
});

it('checks every anchor on a resume from a checkpoint without an entry count', function () {
    $first = resumeSegment();
    $this->artisan('chronicle:verify')->assertSuccessful();

    // A resume point from before the backfill.
    DB::table('chronicle_checkpoints')->where('id', $first->id)->update(['entry_count' => null]);

    resumeSegment();

    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])
        ->expectsOutputToContain('Anchors verified: 2')
        ->assertSuccessful();
});

it('lets one late anchor go without holding the checkpoints from before anchoring', function () {
    // Anchoring was turned on later: the first checkpoint never got an anchor.
    resumeSegment(anchored: false);
    resumeSegment();
    $this->artisan('chronicle:verify')->assertSuccessful();

    resumeSegment();
    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])->assertSuccessful();

    // One night the newest checkpoint is not anchored yet.
    $late = resumeSegment(anchored: false);

    foreach ([1, 2] as $ignored) {
        $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])->assertExitCode(1);

        expect(Chronicle::lastVerification()?->failure_id)->toBe($late->id);
    }

    app(CheckpointAnchorer::class)->anchor($late, 'null');

    // The walk reads the whole stream; the anchors are checked from where
    // the failed check stopped, not from the first checkpoint.
    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])
        ->expectsOutput('A verification failed since the last full pass; running full verification.')
        ->expectsOutputToContain('Entries checked: 8')
        ->expectsOutputToContain('Anchors verified: 1')
        ->assertSuccessful();

    resumeSegment();

    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])
        ->expectsOutputToContain('Records checked: 2')
        ->expectsOutputToContain('Anchors verified: 2')
        ->assertSuccessful();
});

it('keeps the anchors before the resume point out of scope after a failure that was not an anchor check', function () {
    resumeSegment(anchored: false);
    resumeSegment();
    $this->artisan('chronicle:verify')->assertSuccessful();

    resumeSegment();

    $entry = Entry::query()->inStream('default')->where('sequence', 1)->firstOrFail();
    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => str_repeat('0', 64)]);

    $this->artisan('chronicle:verify')->assertExitCode(1);

    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => $entry->payload_hash]);

    // The whole stream is walked; the anchors are those a resume would have checked.
    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])
        ->expectsOutputToContain('Entries checked: 6')
        ->expectsOutputToContain('Anchors verified: 2')
        ->assertSuccessful();
});

it('starts the owed check at the earliest checkpoint a failed check stopped at', function () {
    $first = resumeSegment();
    $second = resumeSegment(anchored: false);
    $third = resumeSegment(anchored: false);

    // Two failed checks and no full pass between them: the second checkpoint, then the third.
    $this->artisan('chronicle:verify', ['--from-checkpoint' => $first->id, '--anchors' => true])->assertExitCode(1);
    $this->artisan('chronicle:verify', ['--since-last-checkpoint' => true, '--anchors' => true])->assertExitCode(1);

    $failures = VerificationRun::anchorFailuresSinceFullPass('default');

    expect($failures)->toHaveCount(2)
        ->and($failures[0]->failure_id)->toBe($third->id)
        ->and($failures[1]->failure_id)->toBe($second->id);

    app(CheckpointAnchorer::class)->anchor($third, 'null');

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);

    expect(Chronicle::lastVerification()?->failure_id)->toBe($second->id);

    app(CheckpointAnchorer::class)->anchor($second, 'null');

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutputToContain('Anchors verified: 2')
        ->assertSuccessful();
});

it('checks every anchor when the failed check cannot be placed', function () {
    resumeSegment(anchored: false);
    resumeSegment();

    // As a run written before the outcome columns: failed, and nothing on where.
    VerificationRun::create([
        'mode' => VerificationRun::MODE_ANCHORS,
        'stream' => 'default',
        'verified_count' => 0,
        'status' => VerificationRun::STATUS_FAILED,
    ]);

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('An anchor check failed since the last full pass; checking the anchors as well.')
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);
});

it('checks the anchors when a checkpoint mode falls back to full verification', function (array $options) {
    $first = resumeSegment();
    $unanchored = resumeSegment(anchored: false);

    // A checkpoint from before the backfill.
    DB::table('chronicle_checkpoints')->where('id', $first->id)->update(['head_id' => null, 'entry_count' => null]);

    $options = array_map(fn ($value) => $value === '@first' ? $first->id : $value, $options);

    $this->artisan('chronicle:verify', $options + ['--anchors' => true])
        ->expectsOutputToContain('falling back to full verification')
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);

    expect(Chronicle::lastVerification()?->mode)->toBe('anchors')
        ->and(Chronicle::lastVerification()?->failure_id)->toBe($unanchored->id);

    app(CheckpointAnchorer::class)->anchor($unanchored, 'null');

    $this->artisan('chronicle:verify', $options + ['--anchors' => true])
        ->expectsOutputToContain('Anchors verified: 2')
        ->assertSuccessful();
})->with([
    'checkpoints only' => [['--checkpoints-only' => true]],
    'since the last checkpoint' => [['--since-last-checkpoint' => true]],
    'from a checkpoint' => [['--from-checkpoint' => '@first']],
]);

it('stops at a checkpoint without an entry count before a later one', function () {
    $first = resumeSegment();
    $late = resumeSegment(anchored: false);

    // From before the backfill, and its anchor no longer matches. PostgreSQL
    // sorts null last: the check would stop at the late checkpoint instead.
    DB::table('chronicle_checkpoints')->where('id', $first->id)->update(['head_id' => null, 'entry_count' => null]);
    DB::table('chronicle_checkpoint_anchors')->where('checkpoint_id', $first->id)->update(['proof' => str_repeat('0', 64)]);

    $this->artisan('chronicle:verify', ['--anchors' => true])->assertExitCode(1);

    expect(Chronicle::lastVerification()?->failure_id)->toBe($first->id);

    app(CheckpointAnchorer::class)->anchor($late, 'null');

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);
});

it('starts at the failed checkpoint when it lies before the resume point', function () {
    resumeSegment();
    $this->artisan('chronicle:verify')->assertSuccessful();

    // Two late anchors: the walk's pass points at the second, the check stopped at the first.
    $first = resumeSegment(anchored: false);
    $second = resumeSegment(anchored: false);

    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])->assertExitCode(1);

    app(CheckpointAnchorer::class)->anchor($second, 'null');

    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);

    expect(Chronicle::lastVerification()?->failure_id)->toBe($first->id);
});

it('checks every anchor when only one of the failed checks can be placed', function (array $options) {
    resumeSegment(anchored: false);
    $last = resumeSegment();
    $this->artisan('chronicle:verify')->assertSuccessful();

    foreach ([null, $last->id] as $failureId) {
        VerificationRun::create([
            'mode' => VerificationRun::MODE_ANCHORS,
            'stream' => 'default',
            'verified_count' => 0,
            'status' => VerificationRun::STATUS_FAILED,
            'failure_id' => $failureId,
        ]);
    }

    $this->artisan('chronicle:verify', $options)
        ->expectsOutput('Anchor verification failed.')
        ->assertExitCode(1);
})->with([
    'resume' => [['--resume' => true]],
    'resume with anchors' => [['--resume' => true, '--anchors' => true]],
]);

it('does not bring back an anchor failure from before the last full pass', function () {
    resumeSegment(anchored: false);

    $this->artisan('chronicle:verify', ['--anchors' => true])->assertExitCode(1);
    $this->artisan('chronicle:verify')->assertSuccessful();

    $entry = Entry::query()->inStream('default')->where('sequence', 1)->firstOrFail();
    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => str_repeat('0', 64)]);
    $this->artisan('chronicle:verify')->assertExitCode(1);
    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => $entry->payload_hash]);

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->doesntExpectOutput('An anchor check failed since the last full pass; checking the anchors as well.')
        ->assertSuccessful();
});

it('reads a failed check from before the outcome migration with strict models', function () {
    $migration = require __DIR__.'/../../../database/migrations/2026_06_06_000011_add_outcome_to_chronicle_verification_runs.php';
    $migration->down();

    resumeSegment(anchored: false);
    Model::shouldBeStrict();

    try {
        $this->artisan('chronicle:verify', ['--anchors' => true])->assertExitCode(1);
        $this->artisan('chronicle:verify', ['--resume' => true])
            ->expectsOutput('Anchor verification failed.')
            ->assertExitCode(1);
    } finally {
        Model::shouldBeStrict(false);
        $migration->up();
    }
});
