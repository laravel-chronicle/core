<?php

declare(strict_types=1);

use Chronicle\Anchoring\AnchorManager;
use Chronicle\Anchoring\CheckpointAnchorer;
use Chronicle\Anchoring\NullAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Events\AnchorVerificationFailed;
use Chronicle\Events\AnchorVerificationPassed;
use Chronicle\Events\VerificationFailed;
use Chronicle\Events\VerificationPassed;
use Chronicle\Facades\Chronicle;
use Chronicle\Tests\Fakes\FlakyAnchor;
use Chronicle\Verification\VerificationRun;
use Chronicle\Verification\VerificationScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->useEloquentDriver();
    config([
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => ['null' => ['provider' => NullAnchor::class]],
    ]);
    // Anchoring is driven explicitly, so a checkpoint can be left without one.
    Queue::fake();

    // What was fired, in order, with the last recorded run at that moment.
    $this->fired = [];
    Event::listen(
        [VerificationPassed::class, VerificationFailed::class, AnchorVerificationPassed::class, AnchorVerificationFailed::class],
        function (object $event): void {
            $this->fired[] = ['event' => $event, 'lastRun' => lastRunId()];
        },
    );
});

function lastRunId(): ?string
{
    return VerificationRun::query()->latestFirst()->first()?->id;
}

/**
 * Two entries and a checkpoint over them, with or without an anchor.
 */
function commandSegment(string $stream = 'default', bool $anchored = true): Checkpoint
{
    recordInStream($stream);
    recordInStream($stream);
    $checkpoint = app(CheckpointCreator::class)->create($stream);

    if ($anchored) {
        app(CheckpointAnchorer::class)->anchor($checkpoint, 'null');
    }

    return $checkpoint;
}

function tamperCommandEntry(int $sequence, string $stream = 'default'): Entry
{
    $entry = Entry::query()->inStream($stream)->where('sequence', $sequence)->firstOrFail();
    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => str_repeat('0', 64)]);

    return $entry;
}

/**
 * The classes of the events fired, in order.
 *
 * @param  list<array{event: object, lastRun: string|null}>  $fired
 * @return list<class-string>
 */
function firedClasses(array $fired): array
{
    return array_map(fn (array $one) => $one['event']::class, $fired);
}

dataset('verify modes', [
    'full' => [[], 'full'],
    'resume' => [['--resume' => true], 'resume'],
    'since the last checkpoint' => [['--since-last-checkpoint' => true], 'since-last-checkpoint'],
    'from a checkpoint' => [['--from-checkpoint' => '@first'], 'from-checkpoint'],
    'between checkpoints' => [['--from-checkpoint' => '@first', '--to-checkpoint' => '@last'], 'from-checkpoint'],
    'entry range' => [['--from' => '@entry', '--to' => '@entry'], 'entry-range'],
]);

/**
 * A ledger every mode has something to read in: two checkpoints, a passed run
 * to resume from after the first, and an entry after the last.
 *
 * @param  array<string, string|bool>  $options
 * @return array<string, string|bool>
 */
function ledgerForModes(object $test, array $options): array
{
    $first = commandSegment();
    $test->artisan('chronicle:verify')->assertExitCode(0)->run();
    $last = commandSegment();
    recordInStream('default');
    $test->fired = [];

    $ids = ['@first' => $first->id, '@last' => $last->id, '@entry' => Entry::query()->where('sequence', 3)->firstOrFail()->id];

    return array_map(fn (string|bool $value) => is_string($value) ? $ids[$value] : $value, $options);
}

it('fires one event for a passed run, with its scope and run', function (array $options, string $mode) {
    $options = ledgerForModes($this, $options);

    $this->artisan('chronicle:verify', $options)->assertExitCode(0)->run();

    $run = VerificationRun::query()->latestFirst()->firstOrFail();

    expect($this->fired)->toHaveCount(1)
        ->and($this->fired[0]['event'])->toBeInstanceOf(VerificationPassed::class)
        ->and($this->fired[0]['event']->scope)->toBe(VerificationScope::from($mode))
        ->and($this->fired[0]['event']->stream)->toBe('default')
        ->and($this->fired[0]['event']->checked)->toBe($run->verified_count)->toBeGreaterThan(0)
        ->and($this->fired[0]['event']->runId)->toBe($run->id)
        ->and($this->fired[0]['lastRun'])->toBe($run->id)
        ->and($run->mode)->toBe($mode);
})->with('verify modes');

it('fires one event for a failed run, with its scope, place and run', function (array $options, string $mode) {
    $options = ledgerForModes($this, $options);
    $entry = tamperCommandEntry($mode === 'since-last-checkpoint' ? 5 : 3);

    $this->artisan('chronicle:verify', $options)->assertExitCode(1)->run();

    $run = VerificationRun::query()->latestFirst()->firstOrFail();

    expect($this->fired)->toHaveCount(1)
        ->and($this->fired[0]['event'])->toBeInstanceOf(VerificationFailed::class)
        ->and($this->fired[0]['event']->scope)->toBe(VerificationScope::from($mode))
        ->and($this->fired[0]['event']->failureCode)->toBe('payload_hash_mismatch')
        ->and($this->fired[0]['event']->entryId)->toBe($entry->id)->toBe($run->failure_id)
        ->and($this->fired[0]['event']->sequence)->toBe($run->failure_sequence)
        ->and($this->fired[0]['event']->runId)->toBe($run->id)
        ->and($this->fired[0]['lastRun'])->toBe($run->id);
})->with('verify modes');

it('fires for --checkpoints-only', function () {
    $first = commandSegment();
    commandSegment();

    $this->artisan('chronicle:verify', ['--checkpoints-only' => true])->assertExitCode(0)->run();
    DB::table('chronicle_checkpoints')->where('id', $first->id)->update(['chain_hash' => str_repeat('0', 64)]);
    $this->artisan('chronicle:verify', ['--checkpoints-only' => true])->assertExitCode(1)->run();

    [$passed, $failed] = array_column($this->fired, 'event');

    expect($this->fired)->toHaveCount(2)
        ->and($passed)->toBeInstanceOf(VerificationPassed::class)
        ->and($passed->scope)->toBe(VerificationScope::CheckpointsOnly)
        ->and($passed->checked)->toBe(2)
        ->and($passed->fromSequence)->toBeNull()
        ->and($failed)->toBeInstanceOf(VerificationFailed::class)
        ->and($failed->scope)->toBe(VerificationScope::CheckpointsOnly)
        ->and($failed->checkpointId)->toBe($first->id)
        ->and($failed->entryId)->toBeNull()
        ->and($failed->runId)->toBe(lastRunId());
});

it('fires for a bad signature on a checkpoint it was given', function (string $bad) {
    $checkpoints = ['from' => commandSegment(), 'to' => commandSegment()];
    DB::table('chronicle_checkpoints')->where('id', $checkpoints[$bad]->id)->update(['signature' => base64_encode(str_repeat('0', 64))]);

    $this->artisan('chronicle:verify', ['--from-checkpoint' => $checkpoints['from']->id, '--to-checkpoint' => $checkpoints['to']->id])
        ->assertExitCode(1)->run();

    $run = VerificationRun::query()->sole();

    expect($this->fired)->toHaveCount(1)
        ->and($this->fired[0]['event'])->toEqual(new VerificationFailed(
            scope: VerificationScope::FromCheckpoint,
            stream: 'default',
            failureCode: 'checkpoint_signature_invalid',
            entryId: null,
            sequence: null,
            checkpointId: $checkpoints[$bad]->id,
            fromSequence: null,
            toSequence: null,
            runId: $run->id,
        ))
        ->and($run->failure_code)->toBe('checkpoint_signature_invalid')
        ->and($run->failure_id)->toBe($checkpoints[$bad]->id);
})->with(['from', 'to']);

it('fires one event per stream with --all-streams', function () {
    foreach (['default', 'tenant:1', 'tenant:2'] as $stream) {
        commandSegment($stream);
    }
    tamperCommandEntry(2, 'tenant:1');

    $this->artisan('chronicle:verify', ['--all-streams' => true])->assertExitCode(1)->run();

    expect(array_map(fn (array $one) => [$one['event']->stream, $one['event']::class], $this->fired))->toEqualCanonicalizing([
        ['default', VerificationPassed::class],
        ['tenant:1', VerificationFailed::class],
        ['tenant:2', VerificationPassed::class],
    ]);
});

it('fires the event of the walk, then the one of the anchors', function (bool $anchored, int $exitCode, string $event) {
    commandSegment();
    $last = commandSegment(anchored: $anchored);

    $this->artisan('chronicle:verify', ['--anchors' => true])->assertExitCode($exitCode)->run();

    $walk = VerificationRun::query()->where('mode', 'full')->sole();

    expect(firedClasses($this->fired))->toBe([VerificationPassed::class, $event])
        ->and($this->fired[0]['event']->runId)->toBe($walk->id)
        // Both runs are on record before the first listener is called: one
        // that ends the process cannot leave the pass without the failure.
        ->and($this->fired[0]['lastRun'])->toBe(lastRunId())
        ->and($this->fired[1]['lastRun'])->toBe(lastRunId());

    if ($anchored) {
        expect($this->fired[1]['event'])->toEqual(new AnchorVerificationPassed(checked: 2, stream: 'default'));
    } else {
        expect($this->fired[1]['event']->failures)->toHaveCount(1)
            ->and($this->fired[1]['event']->failures[0]->checkpointId)->toBe($last->id)
            ->and(Chronicle::lastVerification()?->mode)->toBe('anchors');
    }
})->with([
    'pass' => [true, 0, AnchorVerificationPassed::class],
    'fail' => [false, 1, AnchorVerificationFailed::class],
]);

it('fires only the failure of the walk when the anchors are not reached', function () {
    commandSegment();
    tamperCommandEntry(1);

    $this->artisan('chronicle:verify', ['--anchors' => true])->assertExitCode(1)->run();

    expect(firedClasses($this->fired))->toBe([VerificationFailed::class]);
});

it('fires nothing when the anchor check throws', function () {
    commandSegment();
    config(['chronicle.anchoring.providers' => []]);
    app()->forgetInstance(AnchorManager::class);

    expect(fn () => $this->artisan('chronicle:verify', ['--anchors' => true])->run())->toThrow(InvalidArgumentException::class)
        ->and($this->fired)->toBe([])
        ->and(VerificationRun::query()->count())->toBe(0);
});

it('records a failed anchor check when the provider stops answering after it', function () {
    commandSegment();
    FlakyAnchor::$asked = 0;
    config(['chronicle.anchoring.providers' => ['null' => ['provider' => FlakyAnchor::class]]]);
    app()->forgetInstance(AnchorManager::class);

    $this->artisan('chronicle:verify', ['--anchors' => true])->assertExitCode(1)->run();

    expect(Chronicle::lastVerification()?->mode)->toBe('anchors')
        ->and(Chronicle::lastVerification()?->isPassed())->toBeFalse()
        ->and(firedClasses($this->fired))->toBe([VerificationPassed::class, AnchorVerificationFailed::class]);
});

it('fires once for --entry', function () {
    commandSegment();
    $entry = tamperCommandEntry(2);

    $this->artisan('chronicle:verify', ['--entry' => $entry->id])->assertExitCode(1)->run();

    expect($this->fired)->toHaveCount(1)
        ->and($this->fired[0]['event']->scope)->toBe(VerificationScope::Entry)
        ->and($this->fired[0]['event']->entryId)->toBe($entry->id)
        ->and($this->fired[0]['event']->runId)->toBeNull();
});

it('fires nothing when nothing was verified', function (array $options) {
    commandSegment();

    $this->artisan('chronicle:verify', $options)->assertExitCode(1)->run();

    expect($this->fired)->toBe([]);
})->with([
    'unknown stream' => [['--stream' => 'tenant:99']],
    'unknown checkpoint' => [['--from-checkpoint' => '01J2Q5M2M8M0P0X2A9BTD3M7D1']],
    'half a range' => [['--from' => '01J2Q5M2M8M0P0X2A9BTD3M7D1']],
]);

it('fires without the runs table', function (array $options, array $events) {
    commandSegment();
    config(['chronicle.tables.verification_runs' => 'chronicle_no_such_table']);
    Event::forget(VerificationPassed::class);
    Event::forget(AnchorVerificationPassed::class);
    Event::listen([VerificationPassed::class, AnchorVerificationPassed::class], function (object $event): void {
        $this->fired[] = ['event' => $event, 'lastRun' => null];
    });

    $this->artisan('chronicle:verify', $options)->assertExitCode(0)->run();

    expect(firedClasses($this->fired))->toBe($events)
        ->and($this->fired[0]['event']->runId)->toBeNull();
})->with([
    'walk' => [[], [VerificationPassed::class]],
    'walk and anchors' => [['--anchors' => true], [VerificationPassed::class, AnchorVerificationPassed::class]],
]);

it('checks and records the other streams when a listener throws', function () {
    Exceptions::fake();
    Event::listen([VerificationPassed::class, VerificationFailed::class], fn () => throw new RuntimeException('webhook down'));
    foreach (['default', 'tenant:1', 'tenant:2'] as $stream) {
        commandSegment($stream);
    }
    tamperCommandEntry(2);

    $this->artisan('chronicle:verify', ['--all-streams' => true])
        ->expectsOutput('1 of 3 stream(s) failed verification: default')
        ->assertExitCode(1)->run();

    expect(VerificationRun::query()->orderBy('stream')->pluck('status', 'stream')->all())->toBe([
        'default' => 'failed',
        'tenant:1' => 'completed',
        'tenant:2' => 'completed',
    ]);

    Exceptions::assertReportedCount(3);
});

it('lets a listener record an entry about the failure', function () {
    commandSegment();
    $entry = tamperCommandEntry(2);
    Event::listen(fn (VerificationFailed $event) => recordInStream('default', 'ledger.verification_failed'));

    $this->artisan('chronicle:verify')->expectsOutput('Entry: '.$entry->id)->assertExitCode(1)->run();

    expect(Entry::query()->where('action', 'ledger.verification_failed')->count())->toBe(1)
        ->and(Chronicle::lastVerification()?->failure_id)->toBe($entry->id);
});
