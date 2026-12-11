<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Signing\KeyRing;
use Chronicle\Support\CanonicalPayloadSerializer;
use Chronicle\Verification\CheckpointChainVerifier;
use Chronicle\Verification\EntryVerifier;
use Chronicle\Verification\IntegrityVerifier;
use Chronicle\Verification\VerificationFailure;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->useEloquentDriver();
});

function writeInterleaved(int $rounds = 3): void
{
    for ($i = 1; $i <= $rounds; $i++) {
        recordInStream('tenant:1', "a.event{$i}");
        recordInStream('tenant:2', "b.event{$i}");
        recordInStream('default', "d.event{$i}");
    }
}

it('verifies streams written interleaved, each on its own', function () {
    writeInterleaved();

    $verifier = app(IntegrityVerifier::class);

    foreach (['default', 'tenant:1', 'tenant:2'] as $stream) {
        $result = $verifier->forStream($stream)->verify();

        expect($result->isValid())->toBeTrue("stream [$stream]")
            ->and($result->checked())->toBe(3);
    }
});

it('verifies the default stream unless told otherwise', function () {
    writeInterleaved();

    $result = app(IntegrityVerifier::class)->verify();

    expect($result->isValid())->toBeTrue()
        ->and($result->checked())->toBe(3);
});

it('leaves the verifier it is asked for another stream untouched', function () {
    $verifier = app(IntegrityVerifier::class);

    $other = $verifier->forStream('tenant:1');

    expect($verifier->stream())->toBe('default')
        ->and($other->stream())->toBe('tenant:1');
});

it('fails only the stream that was tampered with', function () {
    writeInterleaved();

    $victim = Entry::query()->inStream('tenant:1')->where('sequence', 2)->firstOrFail();

    DB::table('chronicle_entries')->where('id', $victim->id)->update(['payload_hash' => str_repeat('0', 64)]);

    $verifier = app(IntegrityVerifier::class);

    $failed = $verifier->forStream('tenant:1')->verify();

    expect($failed->isValid())->toBeFalse()
        ->and($failed->entryId())->toBe($victim->id)
        ->and($verifier->forStream('tenant:2')->verify()->isValid())->toBeTrue()
        ->and($verifier->forStream('default')->verify()->isValid())->toBeTrue();
});

it('detects a payload altered in place, and fails that stream alone', function () {
    writeInterleaved();

    $victim = Entry::query()->inStream('tenant:2')->where('sequence', 1)->firstOrFail();
    $payload = $victim->payload;
    $payload['action'] = 'b.rewritten';

    DB::table('chronicle_entries')->where('id', $victim->id)->update(['payload' => json_encode($payload)]);

    $verifier = app(IntegrityVerifier::class);

    expect($verifier->forStream('tenant:2')->verify()->failureType())->toBe(VerificationFailure::PayloadHashMismatch->value)
        ->and($verifier->forStream('tenant:1')->verify()->isValid())->toBeTrue();
});

it('detects an entry moved to another stream', function () {
    writeInterleaved();

    $moved = Entry::query()->inStream('tenant:1')->where('sequence', 3)->firstOrFail();

    // Re-label the head of tenant:1 as the next entry of tenant:2.
    DB::table('chronicle_entries')->where('id', $moved->id)->update(['stream' => 'tenant:2', 'sequence' => 4]);

    $verifier = app(IntegrityVerifier::class);

    expect($verifier->forStream('tenant:2')->verify()->isValid())->toBeFalse()
        ->and($verifier->forStream('tenant:2')->verify()->failureType())->toBeIn([
            VerificationFailure::ColumnPayloadDivergence->value,
            VerificationFailure::ChainHashMismatch->value,
        ]);
});

it('detects a stream renamed wholesale: its genesis no longer matches', function () {
    recordInStream('tenant:1');
    recordInStream('tenant:1');

    $payloadHashes = Entry::query()->inStream('tenant:1')->orderBy('sequence')->pluck('payload_hash')->all();

    DB::table('chronicle_entries')->update(['stream' => 'tenant:9']);

    $result = app(IntegrityVerifier::class)->forStream('tenant:9')->verify();

    // The stream name is in the hashed payload, so the divergence check
    // catches it even before the chain does.
    expect($result->isValid())->toBeFalse()
        ->and($result->failureType())->toBe(VerificationFailure::ColumnPayloadDivergence->value)
        ->and($payloadHashes)->toHaveCount(2);
});

it('fails a rename that rewrites the payload too, on the genesis seed', function () {
    recordInStream('tenant:1');

    $entry = Entry::query()->firstOrFail();
    $payload = $entry->payload;
    $payload['stream'] = 'tenant:9';

    $payloadHash = hash('sha256', app(CanonicalPayloadSerializer::class)->serialize($payload));

    // Everything an attacker holding the database can rewrite, short of a re-chain
    // from the right genesis: payload, its hash, and a chain hash seeded the old way.
    DB::table('chronicle_entries')->where('id', $entry->id)->update([
        'stream' => 'tenant:9',
        'payload' => json_encode($payload),
        'payload_hash' => $payloadHash,
        'chain_hash' => hash('sha256', hash('sha256', 'chronicle:stream:tenant:1').$payloadHash),
    ]);

    $result = app(IntegrityVerifier::class)->forStream('tenant:9')->verify();

    expect($result->isValid())->toBeFalse()
        ->and($result->failureType())->toBe(VerificationFailure::ChainHashMismatch->value);
});

it('does not see another stream\'s entries when verifying a single entry', function () {
    writeInterleaved();

    $entries = Entry::query()->inStream('tenant:1')->orderBy('sequence')->get();

    foreach ($entries as $entry) {
        expect(app(EntryVerifier::class)->verify($entry->id)->isValid())->toBeTrue();
    }

    DB::table('chronicle_entries')->where('id', $entries[1]->id)->update(['payload_hash' => str_repeat('1', 64)]);

    expect(app(EntryVerifier::class)->verify($entries[1]->id)->isValid())->toBeFalse()
        ->and(app(EntryVerifier::class)->verify(Entry::query()->inStream('tenant:2')->firstOrFail()->id)->isValid())->toBeTrue();
});

it('creates a checkpoint chain per stream', function () {
    writeInterleaved(2);

    $creator = app(CheckpointCreator::class);

    $a1 = $creator->create('tenant:1');
    recordInStream('tenant:1', 'a.more');
    $a2 = $creator->create('tenant:1');
    $b1 = $creator->create('tenant:2');

    expect($a1->stream)->toBe('tenant:1')
        ->and($a1->entry_count)->toBe(2)
        ->and($a2->entry_count)->toBe(3)
        ->and($a2->previous_checkpoint_id)->toBe($a1->id)
        ->and($b1->previous_checkpoint_id)->toBeNull()
        ->and($b1->entry_count)->toBe(2)
        ->and(Entry::query()->inStream('tenant:1')->whereNull('checkpoint_id')->count())->toBe(0)
        ->and(Entry::query()->inStream('default')->whereNull('checkpoint_id')->count())->toBe(2);

    $chain = app(CheckpointChainVerifier::class);

    expect($chain->forStream('tenant:1')->verify()->checked())->toBe(2)
        ->and($chain->forStream('tenant:2')->verify()->checked())->toBe(1)
        ->and($chain->forStream('default')->verify()->checked())->toBe(0)
        ->and($chain->forStream('tenant:1')->verify()->isValid())->toBeTrue();
});

it('refuses to checkpoint a stream that has no entries', function () {
    recordInStream('tenant:1');

    app(CheckpointCreator::class)->create('tenant:2');
})->throws(RuntimeException::class, 'stream [tenant:2] is empty');

it('verifies a stream with checkpoints, and fails one whose checkpoint was tampered with', function () {
    writeInterleaved(2);

    $checkpoint = app(CheckpointCreator::class)->create('tenant:1');

    $verifier = app(IntegrityVerifier::class);

    expect($verifier->forStream('tenant:1')->verify()->isValid())->toBeTrue();

    DB::table('chronicle_checkpoints')->where('id', $checkpoint->id)->update(['signature' => base64_encode(random_bytes(64))]);

    expect($verifier->forStream('tenant:1')->verify()->failureType())->toBe(VerificationFailure::CheckpointSignatureInvalid->value)
        ->and($verifier->forStream('tenant:2')->verify()->isValid())->toBeTrue();
});

it('signs a non-default checkpoint together with its stream', function () {
    recordInStream('tenant:1');
    recordInStream('tenant:2');

    $checkpoint = app(CheckpointCreator::class)->create('tenant:1');

    // The same checkpoint presented as another stream's no longer verifies.
    DB::table('chronicle_checkpoints')->where('id', $checkpoint->id)->update(['stream' => 'tenant:2']);

    $result = app(CheckpointChainVerifier::class)->forStream('tenant:2')->verify();

    expect($result->isValid())->toBeFalse();
});

it('does not accept the legacy bare-chain-hash signature for a non-default stream', function () {
    recordInStream('tenant:1');

    $checkpoint = app(CheckpointCreator::class)->create('tenant:1');

    $legacy = app(KeyRing::class)->active()->sign($checkpoint->chain_hash);

    DB::table('chronicle_checkpoints')->where('id', $checkpoint->id)->update(['signature' => $legacy]);

    expect(app(CheckpointChainVerifier::class)->forStream('tenant:1')->verify()->failureType())
        ->toBe(VerificationFailure::CheckpointSignatureInvalid->value);
});

it('fails an entry stamped with another stream\'s checkpoint', function () {
    recordInStream('tenant:1');
    recordInStream('tenant:2');

    app(CheckpointCreator::class)->create('tenant:1');
    $other = app(CheckpointCreator::class)->create('tenant:2');

    DB::table('chronicle_entries')->where('stream', 'tenant:1')->update(['checkpoint_id' => $other->id]);

    expect(app(IntegrityVerifier::class)->forStream('tenant:1')->verify()->failureType())
        ->toBe(VerificationFailure::StreamMismatch->value);
});

it('verifies from a checkpoint of its own stream only', function () {
    writeInterleaved(2);

    $mine = app(CheckpointCreator::class)->create('tenant:1');
    $theirs = app(CheckpointCreator::class)->create('tenant:2');
    recordInStream('tenant:1', 'a.after');

    $verifier = app(IntegrityVerifier::class)->forStream('tenant:1');

    $ok = $verifier->verifyFrom($mine);

    expect($ok->isValid())->toBeTrue()
        ->and($ok->checked())->toBe(1)
        ->and($verifier->verifyFrom($theirs)->failureType())->toBe(VerificationFailure::StreamMismatch->value);
});

it('verifies an entry range inside one stream', function () {
    writeInterleaved(4);

    app(CheckpointCreator::class)->create('tenant:1');
    recordInStream('tenant:1', 'a.tail');

    $verifier = app(IntegrityVerifier::class)->forStream('tenant:1');

    expect($verifier->verifyEntryRange(2, 3)->isValid())->toBeTrue()
        ->and($verifier->verifyEntryRange(1, 5)->isValid())->toBeTrue()
        ->and($verifier->verifyEntryRange(2, 3)->checked())->toBeGreaterThan(0);
});

it('verifies a pruned stream from its checkpoint without touching the others', function () {
    writeInterleaved(3);

    $checkpoint = app(CheckpointCreator::class)->create('tenant:1');
    recordInStream('tenant:1', 'a.after');

    DB::table('chronicle_entries')->where('stream', 'tenant:1')->where('sequence', '<=', 3)->delete();

    $verifier = app(IntegrityVerifier::class);

    expect($verifier->forStream('tenant:1')->verify()->isValid())->toBeFalse()
        ->and($verifier->forStream('tenant:1')->verifyFrom($checkpoint)->isValid())->toBeTrue()
        ->and($verifier->forStream('tenant:2')->verify()->isValid())->toBeTrue();
});

it('keeps the head of each stream apart when a checkpoint looks for its head', function () {
    recordInStream('tenant:1');
    recordInStream('tenant:2');

    $a = app(CheckpointCreator::class)->create('tenant:1');
    $b = app(CheckpointCreator::class)->create('tenant:2');

    $headA = Entry::query()->whereKey($a->head_id)->firstOrFail();
    $headB = Entry::query()->whereKey($b->head_id)->firstOrFail();

    expect($headA->stream)->toBe('tenant:1')
        ->and($headB->stream)->toBe('tenant:2')
        ->and(Checkpoint::query()->inStream('tenant:1')->count())->toBe(1);
});

it('is unaffected by the entry model scopes of Chronicle::query()', function () {
    writeInterleaved(2);

    expect(Chronicle::query()->count())->toBe(6)
        ->and(Chronicle::stream('tenant:1')->query()->count())->toBe(2)
        ->and(Chronicle::query()->inStream('tenant:2')->count())->toBe(2);
});
