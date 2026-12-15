<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Events\VerificationFailed;
use Chronicle\Events\VerificationPassed;
use Chronicle\Lifecycle\LegalHold;
use Chronicle\Support\CanonicalPayloadSerializer;
use Chronicle\Verification\IntegrityVerifier;
use Chronicle\Verification\VerificationFailure;
use Chronicle\Verification\VerificationResult;
use Chronicle\Verification\VerificationScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/*
 * verifyRetained() verifies what is left of a pruned stream, and is verify()
 * on one that was not pruned (#330).
 */

beforeEach(function () {
    $this->useEloquentDriver();
    Queue::fake();
});

/** Four entries in a stream, one per subject given, and a checkpoint over them. */
function retainedSegment(array $subjects = ['s', 's', 's', 's'], string $stream = 'default'): Checkpoint
{
    foreach ($subjects as $subject) {
        recordInStream($stream, subject: $subject);
    }

    return app(CheckpointCreator::class)->create($stream);
}

function retainedEntries(string $stream = 'default'): Builder
{
    return DB::table('chronicle_entries')->where('stream', $stream);
}

/** Sequences 1-12 with checkpoints at 4, 8 and 12, and 1-6 gone. */
function prunedTo7(string $stream = 'default'): void
{
    foreach (range(1, 3) as $ignored) {
        retainedSegment(stream: $stream);
    }

    retainedEntries($stream)->where('sequence', '<=', 6)->delete();
}

/**
 * Change an entry and its payload hash to match, as a forger would: only the
 * chain can tell.
 */
function forgeEntry(int $sequence, string $stream = 'default'): void
{
    $payload = json_decode((string) retainedEntries($stream)->where('sequence', $sequence)->value('payload'), true);
    $payload['action'] = 'forged.action';

    retainedEntries($stream)->where('sequence', $sequence)->update([
        'payload' => json_encode($payload),
        'action' => 'forged.action',
        'payload_hash' => hash('sha256', app(CanonicalPayloadSerializer::class)->serialize($payload)),
    ]);
}

function retained(string $stream = 'default'): VerificationResult
{
    return app(IntegrityVerifier::class)->forStream($stream)->verifyRetained();
}

it('is verify() on a stream that was not pruned', function () {
    foreach (range(1, 3) as $ignored) {
        retainedSegment();
    }

    Event::fake([VerificationPassed::class]);
    $full = app(IntegrityVerifier::class)->verify();
    $result = retained();

    expect($result->isValid())->toBeTrue()
        ->and([$result->checked(), $result->fromSequence(), $result->toSequence()])
        ->toBe([$full->checked(), $full->fromSequence(), $full->toSequence()])
        ->and([$result->checked(), $result->fromSequence(), $result->toSequence()])->toBe([12, 1, 12]);

    Event::assertDispatchedTimes(VerificationPassed::class, 2);
    Event::assertDispatched(fn (VerificationPassed $event) => $event->scope === VerificationScope::Full && $event->checked === 12);
});

it('verifies what is left of a pruned stream', function () {
    prunedTo7();
    Event::fake([VerificationPassed::class]);

    $result = retained();

    // Entry 7 has no previous entry left to tie it to the chain: the chain
    // binds what follows it.
    expect($result->isValid())->toBeTrue()
        ->and([$result->checked(), $result->fromSequence(), $result->toSequence()])->toBe([5, 8, 12])
        ->and(app(IntegrityVerifier::class)->verify()->isValid())->toBeFalse();

    Event::assertDispatched(fn (VerificationPassed $event) => $event->checked === 5 && $event->fromSequence === 8 && $event->toSequence === 12);
});

it('fails on a forged entry the chain binds', function (int $sequence) {
    prunedTo7();
    forgeEntry($sequence);

    expect(retained()->isValid())->toBeFalse();
})->with(['the head of the oldest checkpoint left' => 8, 'a later one' => 10, 'the last one' => 12]);

it('does not count the first entry left as verified', function () {
    prunedTo7();
    forgeEntry(7);

    expect(retained()->fromSequence())->toBe(8);
});

it('starts after the head of a checkpoint when that is the first entry left', function () {
    foreach (range(1, 3) as $ignored) {
        retainedSegment();
    }

    retainedEntries()->where('sequence', '<=', 7)->delete();
    $result = retained();

    expect($result->isValid())->toBeTrue()
        ->and([$result->checked(), $result->fromSequence(), $result->toSequence()])->toBe([4, 9, 12]);
});

it('fails when nothing the chain binds is left', function () {
    foreach (range(1, 3) as $ignored) {
        retainedSegment();
    }

    retainedEntries()->where('sequence', '<=', 11)->delete();
    $result = retained();

    // Not a mismatch: nothing the chain binds can be verified before the next
    // entry is recorded (#341).
    expect($result->isValid())->toBeFalse()
        ->and($result->failureType())->toBe(VerificationFailure::NothingBound->value)
        ->and($result->failureSequence())->toBe(12)
        ->and($result->entryId())->toBe(retainedEntries()->where('sequence', 12)->value('id'));
});

it('fails on the entry itself when the one left was changed', function () {
    foreach (range(1, 3) as $ignored) {
        retainedSegment();
    }

    retainedEntries()->where('sequence', '<=', 11)->delete();
    retainedEntries()->where('sequence', 12)->update(['payload_hash' => str_repeat('0', 64)]);

    expect(retained()->failureType())->toBe(VerificationFailure::PayloadHashMismatch->value);
});

it('announces nothing_bound as a failure from the checkpoint', function () {
    foreach (range(1, 3) as $ignored) {
        retainedSegment();
    }

    retainedEntries()->where('sequence', '<=', 11)->delete();
    Event::fake([VerificationFailed::class]);

    retained();

    Event::assertDispatchedTimes(VerificationFailed::class, 1);
    Event::assertDispatched(fn (VerificationFailed $event) => $event->failureCode === 'nothing_bound'
        && $event->scope === VerificationScope::FromCheckpoint
        && $event->sequence === 12);
});

it('fails on an entry whose payload hash does not match', function (int $sequence) {
    prunedTo7();
    $id = retainedEntries()->where('sequence', $sequence)->value('id');
    retainedEntries()->where('sequence', $sequence)->update(['payload_hash' => str_repeat('0', 64)]);

    $result = retained();

    expect($result->isValid())->toBeFalse()
        ->and($result->entryId())->toBe($id);
})->with(['the first one left' => 7, 'the head of the oldest checkpoint left' => 8, 'a later one' => 10, 'the last one' => 12]);

it('fails when an entry is missing from what is left', function (int $missing) {
    prunedTo7();
    retainedEntries()->where('sequence', $missing)->delete();

    expect(retained()->isValid())->toBeFalse();
})->with([8, 9, 10]);

it('fails when the entries before the oldest checkpoint left do not lead to it', function () {
    prunedTo7();
    retainedEntries()->where('sequence', 8)->update(['chain_hash' => str_repeat('a', 64)]);

    expect(retained()->isValid())->toBeFalse();
});

it('fails when the signature of the oldest checkpoint left is not valid', function () {
    prunedTo7();
    $checkpoint = retainedEntries()->where('sequence', 8)->value('checkpoint_id');
    DB::table('chronicle_checkpoints')->where('id', $checkpoint)->update(['signature' => base64_encode(str_repeat('0', 64))]);

    expect(retained()->isValid())->toBeFalse();
});

it('fails as verify() when no checkpoint is left to verify against', function () {
    retainedSegment();
    recordInStream('default');
    recordInStream('default');
    retainedEntries()->where('sequence', '<=', 5)->delete();

    $result = retained();

    expect($result->isValid())->toBeFalse()
        ->and($result->failureType())->toBe(app(IntegrityVerifier::class)->verify()->failureType());
});

it('fails when an entry is missing from a stream that was not pruned', function () {
    foreach (range(1, 3) as $ignored) {
        retainedSegment();
    }

    retainedEntries()->where('sequence', 6)->delete();

    expect(retained()->isValid())->toBeFalse();
});

it('reads the entries that a legal hold kept in front of the gap', function () {
    LegalHold::place('stdClass', 'held', stream: 'default');
    retainedSegment(['s', 'held', 's', 's']);
    retainedSegment();
    retainedSegment();
    retainedEntries()->where('sequence', '<=', 6)->where('subject_id', '!=', 'held')->delete();

    $result = retained();

    // The held entry is read, but nothing ties it to the chain.
    expect($result->isValid())->toBeTrue()
        ->and([$result->checked(), $result->fromSequence(), $result->toSequence()])->toBe([5, 8, 12]);

    retainedEntries()->where('sequence', 2)->update(['payload_hash' => str_repeat('0', 64)]);

    expect(retained()->isValid())->toBeFalse();

    forgeEntry(2);

    expect(retained()->fromSequence())->toBe(8);
});

it('verifies a pruned named stream on its own', function () {
    prunedTo7('tenant:12');
    retainedSegment();

    $result = retained('tenant:12');

    expect($result->isValid())->toBeTrue()
        ->and([$result->checked(), $result->fromSequence()])->toBe([5, 8])
        ->and(retained()->fromSequence())->toBe(1);
});
