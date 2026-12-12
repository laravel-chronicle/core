<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Events\VerificationFailed;
use Chronicle\Events\VerificationPassed;
use Chronicle\Tests\Fakes\UnwritableLogHandler;
use Chronicle\Verification\CheckpointChainVerifier;
use Chronicle\Verification\EntryVerifier;
use Chronicle\Verification\IntegrityVerifier;
use Chronicle\Verification\VerificationResult;
use Chronicle\Verification\VerificationScope;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

beforeEach(fn () => $this->useEloquentDriver());

/**
 * Two entries and a checkpoint over them, twice.
 *
 * @return array{Checkpoint, Checkpoint}
 */
function twoVerifiableSegments(string $stream = 'default'): array
{
    $checkpoints = [];

    foreach ([1, 2] as $segment) {
        recordInStream($stream);
        recordInStream($stream);
        $checkpoints[] = app(CheckpointCreator::class)->create($stream);
    }

    return $checkpoints;
}

function tamperVerifiableEntry(int $sequence, string $stream = 'default'): Entry
{
    $entry = Entry::query()->inStream($stream)->where('sequence', $sequence)->firstOrFail();
    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => str_repeat('0', 64)]);

    return $entry;
}

function verifyLedgerWith(string $method, Checkpoint $first, Checkpoint $last): VerificationResult
{
    $verifier = app(IntegrityVerifier::class);

    return match ($method) {
        'verify' => $verifier->verify(),
        'verifyFrom first' => $verifier->verifyFrom($first),
        'verifyFrom last' => $verifier->verifyFrom($last),
        'verifySegment' => $verifier->verifySegment($first->chain_hash, 2, 4, $last->chain_hash),
        'verifyEntryRange' => $verifier->verifyEntryRange(3, 3),
        'verifyEntryRange to the head' => $verifier->verifyEntryRange(3, 5),
    };
}

/**
 * The ledger events fired while $verify ran, in order.
 *
 * @return list<VerificationPassed|VerificationFailed>
 */
function ledgerEventsOf(Closure $verify): array
{
    Event::fake([VerificationPassed::class, VerificationFailed::class]);

    $verify();

    return [
        ...Event::dispatched(VerificationPassed::class)->map(fn (array $args) => $args[0])->values()->all(),
        ...Event::dispatched(VerificationFailed::class)->map(fn (array $args) => $args[0])->values()->all(),
    ];
}

it('fires one event when a verification passes', function (string $method, VerificationScope $scope, int $checked, ?int $from, ?int $to) {
    [$first, $last] = twoVerifiableSegments();

    $events = ledgerEventsOf(fn () => verifyLedgerWith($method, $first, $last));

    expect($events)->toEqual([
        new VerificationPassed(scope: $scope, stream: 'default', checked: $checked, fromSequence: $from, toSequence: $to, runId: null),
    ]);
})->with([
    'full' => ['verify', VerificationScope::Full, 4, 1, 4],
    'from a checkpoint' => ['verifyFrom first', VerificationScope::FromCheckpoint, 2, 3, 4],
    'nothing after the checkpoint' => ['verifyFrom last', VerificationScope::FromCheckpoint, 0, null, null],
    'segment' => ['verifySegment', VerificationScope::Segment, 2, 3, 4],
    'entry range, between its checkpoints' => ['verifyEntryRange', VerificationScope::EntryRange, 2, 3, 4],
]);

it('fires one event with the place of the failure', function (string $method, VerificationScope $scope, int $from, int $to) {
    [$first, $last] = twoVerifiableSegments();
    recordInStream('default');
    $entry = tamperVerifiableEntry(3);

    $events = ledgerEventsOf(fn () => verifyLedgerWith($method, $first, $last));

    expect($events)->toEqual([
        new VerificationFailed(
            scope: $scope,
            stream: 'default',
            failureCode: 'payload_hash_mismatch',
            entryId: $entry->id,
            sequence: 3,
            checkpointId: null,
            fromSequence: $from,
            toSequence: $to,
            runId: null,
        ),
    ]);
})->with([
    'full' => ['verify', VerificationScope::Full, 1, 5],
    'from a checkpoint' => ['verifyFrom first', VerificationScope::FromCheckpoint, 3, 5],
    'segment' => ['verifySegment', VerificationScope::Segment, 3, 4],
    'entry range' => ['verifyEntryRange', VerificationScope::EntryRange, 3, 4],
    'entry range past the last checkpoint' => ['verifyEntryRange to the head', VerificationScope::EntryRange, 3, 5],
]);

it('gives the place of every kind of failure in an entry', function (array $change, string $code) {
    twoVerifiableSegments();
    $entry = Entry::query()->where('sequence', 3)->firstOrFail();
    DB::table('chronicle_entries')->where('id', $entry->id)->update($change);

    $events = ledgerEventsOf(fn () => app(IntegrityVerifier::class)->verify());

    expect($events)->toHaveCount(1)
        ->and($events[0]->failureCode)->toBe($code)
        ->and($events[0]->entryId)->toBe($entry->id)
        ->and($events[0]->sequence)->toBe(3)
        ->and($events[0]->checkpointId)->toBeNull();
})->with([
    [['action' => 'changed'], 'column_payload_divergence'],
    [['chain_hash' => str_repeat('0', 64)], 'chain_hash_mismatch'],
]);

it('names the checkpoint when its signature is bad', function (string $method, VerificationScope $scope) {
    [$first, $last] = twoVerifiableSegments();
    DB::table('chronicle_checkpoints')->where('id', $first->id)->update(['signature' => base64_encode(str_repeat('0', 64))]);

    $events = ledgerEventsOf(fn () => verifyLedgerWith($method, $first->refresh(), $last));

    expect($events)->toEqual([
        new VerificationFailed(
            scope: $scope,
            stream: 'default',
            failureCode: 'checkpoint_signature_invalid',
            entryId: null,
            sequence: null,
            checkpointId: $first->id,
            fromSequence: null,
            toSequence: null,
            runId: null,
        ),
    ]);
})->with([
    ['verifyFrom first', VerificationScope::FromCheckpoint],
    ['verifyEntryRange', VerificationScope::EntryRange],
]);

it('names the stream of a failure', function () {
    recordInStream('default');
    twoVerifiableSegments('tenant:1');
    $entry = tamperVerifiableEntry(2, 'tenant:1');

    $events = ledgerEventsOf(function () {
        app(IntegrityVerifier::class)->verify();
        app(IntegrityVerifier::class)->forStream('tenant:1')->verify();
    });

    expect($events)->toHaveCount(2)
        ->and($events[0])->toBeInstanceOf(VerificationPassed::class)
        ->and($events[0]->stream)->toBe('default')
        ->and($events[1])->toBeInstanceOf(VerificationFailed::class)
        ->and($events[1]->stream)->toBe('tenant:1')
        ->and($events[1]->entryId)->toBe($entry->id)
        ->and($events[1]->sequence)->toBe(2);
});

it('points at nothing when every entry of a segment is gone', function () {
    [$first, $last] = twoVerifiableSegments();
    DB::table('chronicle_entries')->where('sequence', '>', 2)->delete();

    $events = ledgerEventsOf(fn () => verifyLedgerWith('verifySegment', $first, $last));

    expect($events)->toHaveCount(1)
        ->and($events[0]->failureCode)->toBe('segment_discontinuous')
        ->and($events[0]->entryId)->toBeNull()
        ->and($events[0]->sequence)->toBeNull()
        ->and($events[0]->checkpointId)->toBeNull();
});

it('passes an empty ledger with no range', function () {
    expect(ledgerEventsOf(fn () => app(IntegrityVerifier::class)->verify()))->toEqual([
        new VerificationPassed(scope: VerificationScope::Full, stream: 'default', checked: 0, fromSequence: null, toSequence: null, runId: null),
    ]);
});

it('fires no event for a range that is not one', function () {
    recordInStream('default');

    expect(ledgerEventsOf(function () {
        expect(fn () => app(IntegrityVerifier::class)->verifyEntryRange(2, 1))->toThrow(InvalidArgumentException::class);
    }))->toBe([]);
});

it('fires for a single entry', function () {
    twoVerifiableSegments('tenant:1');
    $good = Entry::query()->where('sequence', 2)->firstOrFail();
    $bad = tamperVerifiableEntry(3, 'tenant:1');

    $events = ledgerEventsOf(function () use ($good, $bad) {
        app(EntryVerifier::class)->verify($good->id);
        app(EntryVerifier::class)->verify($bad->id);
    });

    expect($events)->toEqual([
        new VerificationPassed(scope: VerificationScope::Entry, stream: 'tenant:1', checked: 1, fromSequence: 2, toSequence: 2, runId: null),
        new VerificationFailed(
            scope: VerificationScope::Entry,
            stream: 'tenant:1',
            failureCode: 'payload_hash_mismatch',
            entryId: $bad->id,
            sequence: 3,
            checkpointId: null,
            fromSequence: 3,
            toSequence: 3,
            runId: null,
        ),
    ]);
});

it('fires not_found for an entry that does not exist', function () {
    $events = ledgerEventsOf(fn () => app(EntryVerifier::class)->verify('01J2Q5M2M8M0P0X2A9BTD3M7D1'));

    expect($events)->toEqual([
        new VerificationFailed(
            scope: VerificationScope::Entry,
            stream: null,
            failureCode: 'not_found',
            entryId: '01J2Q5M2M8M0P0X2A9BTD3M7D1',
            sequence: null,
            checkpointId: null,
            fromSequence: null,
            toSequence: null,
            runId: null,
        ),
    ]);
});

it('fires nothing without events', function () {
    twoVerifiableSegments();
    twoVerifiableSegments('tenant:1');
    $entry = tamperVerifiableEntry(3);

    $events = ledgerEventsOf(function () use ($entry) {
        $verifier = app(IntegrityVerifier::class)->withoutEvents();

        expect($verifier->verify()->hasFailed())->toBeTrue()
            ->and($verifier->verifyEntryRange(3, 3)->hasFailed())->toBeTrue()
            ->and($verifier->forStream('tenant:1')->verify()->isValid())->toBeTrue()
            ->and(app(EntryVerifier::class)->withoutEvents()->verify($entry->id)->isValid())->toBeFalse();
    });

    expect($events)->toBe([]);
});

it('leaves the verifier that withoutEvents() was called on firing', function () {
    recordInStream('default');

    $events = ledgerEventsOf(function () {
        $ledger = app(IntegrityVerifier::class);
        $ledger->withoutEvents();
        $ledger->verify();

        $entry = app(EntryVerifier::class);
        $entry->withoutEvents();
        $entry->verify(Entry::query()->firstOrFail()->id);
    });

    expect($events)->toHaveCount(2);
});

it('fires nothing for a checkpoint chain check', function () {
    [$first] = twoVerifiableSegments();

    expect(ledgerEventsOf(function () use ($first) {
        expect(app(CheckpointChainVerifier::class)->verify()->isValid())->toBeTrue();

        DB::table('chronicle_checkpoints')->where('id', $first->id)->update(['entry_count' => 9]);

        expect(app(CheckpointChainVerifier::class)->verify()->isValid())->toBeFalse();
    }))->toBe([]);
});

it('returns the result when a listener throws', function () {
    Exceptions::fake();
    twoVerifiableSegments();
    $entry = tamperVerifiableEntry(3);
    Event::listen(fn (VerificationFailed $event) => throw new RuntimeException('webhook down'));

    $result = app(IntegrityVerifier::class)->verify();
    $single = app(EntryVerifier::class)->verify($entry->id);

    expect($result->hasFailed())->toBeTrue()
        ->and($result->entryId())->toBe($entry->id)
        ->and($single->isValid())->toBeFalse();

    Exceptions::assertReportedCount(2);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'webhook down');
});

it('starts the range of a pruned ledger at the first entry that is left', function () {
    [$first, $last] = twoVerifiableSegments();
    DB::table('chronicle_entries')->where('sequence', '<=', 2)->delete();

    $events = ledgerEventsOf(fn () => app(IntegrityVerifier::class)->verifyFrom($first));

    expect($events)->toEqual([
        new VerificationPassed(scope: VerificationScope::FromCheckpoint, stream: 'default', checked: 2, fromSequence: 3, toSequence: 4, runId: null),
    ]);
});

it('returns the result when the exception of a listener cannot be reported', function () {
    $this->app->instance(ExceptionHandler::class, new UnwritableLogHandler($this->app));
    recordInStream('default');
    Event::listen(fn (VerificationPassed $event) => throw new RuntimeException('webhook down'));

    $log = tempnam(sys_get_temp_dir(), 'chronicle');
    $previous = ini_set('error_log', $log);

    try {
        expect(app(IntegrityVerifier::class)->verify()->isValid())->toBeTrue()
            ->and(file_get_contents($log))->toContain('webhook down');
    } finally {
        ini_set('error_log', (string) $previous);
        unlink($log);
    }
});

it('verifies on a connection that returns numbers as strings', function () {
    twoVerifiableSegments();
    $entry = tamperVerifiableEntry(3);
    $pdo = DB::connection()->getPdo();
    $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

    try {
        $events = ledgerEventsOf(function () use ($entry) {
            app(IntegrityVerifier::class)->verify();
            app(EntryVerifier::class)->verify($entry->id);
            app(EntryVerifier::class)->verify(Entry::query()->where('sequence', 2)->firstOrFail()->id);
        });
    } finally {
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }

    expect($events)->toHaveCount(3)
        ->and($events[0]->fromSequence)->toBe(2)
        ->and($events[1]->sequence)->toBe(3)
        ->and($events[1]->toSequence)->toBe(4)
        ->and($events[2]->sequence)->toBe(3);
});

it('survives a queue', function () {
    twoVerifiableSegments();
    twoVerifiableSegments('tenant:1');
    tamperVerifiableEntry(3);

    $events = ledgerEventsOf(function () {
        app(IntegrityVerifier::class)->forStream('tenant:1')->verify();
        app(IntegrityVerifier::class)->verify();
    });

    expect($events)->toHaveCount(2)
        ->and(unserialize(serialize($events)))->toEqual($events);
});
