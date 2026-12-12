<?php

declare(strict_types=1);

use Chronicle\Anchoring\CheckpointAnchorer;
use Chronicle\Anchoring\NullAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Verification\VerificationRun;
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

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('An anchor check failed since the last full pass; checking the anchors as well.')
        ->expectsOutputToContain('Anchors verified: 2')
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

    expect(VerificationRun::anchorCheckFailedSinceFullPass('tenant:1'))->toBeFalse()
        ->and(VerificationRun::anchorCheckFailedSinceFullPass('tenant:2'))->toBeTrue();

    resumeSegment(anchored: false, stream: 'tenant:1');

    $this->artisan('chronicle:verify', ['--resume' => true, '--stream' => 'tenant:1'])
        ->expectsOutputToContain('Records checked: 2')
        ->assertSuccessful();

    // With --all-streams each stream decides for itself.
    $this->artisan('chronicle:verify', ['--resume' => true, '--all-streams' => true])
        ->expectsOutputToContain('1 of 2 stream(s) failed verification: tenant:2')
        ->assertExitCode(1);
});
