<?php

declare(strict_types=1);

namespace Chronicle\Verification;

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Entry\Entry;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Facades\Chronicle;
use Chronicle\Signing\KeyRing;
use Chronicle\Streams\StreamName;
use Chronicle\Streams\StreamSchema;
use JsonException;

/**
 * Fast attestation over the checkpoint chain - O(number of checkpoints).
 * Walks checkpoints oldest->newest verifying: signature, that chain_hash equals
 * the head entry's chain_hash, previous_checkpoint_id linkage, and entry_count
 * contiguity. Does NOT recompute per-entry hashes.
 *
 * Walks the default stream's checkpoints; forStream() walks another's. Each
 * stream has its own checkpoint chain.
 */
final class CheckpointChainVerifier
{
    use VerifiesCheckpointSignature;

    protected KeyRing $keyRing;

    protected string $stream = StreamName::DEFAULT;

    public function __construct(KeyRing $keyRing)
    {
        $this->keyRing = $keyRing;
    }

    /**
     * A verifier for another stream. The verifier it is called on is unchanged.
     *
     * @throws InvalidStreamException
     */
    public function forStream(string $stream): static
    {
        $verifier = clone $this;
        $verifier->stream = StreamName::validate($stream);

        return $verifier;
    }

    /**
     * @param  callable(int $processed): void|null  $onProgress
     *
     * @throws JsonException
     */
    public function verify(?callable $onProgress = null): VerificationResult
    {
        StreamSchema::assertReadable();

        $result = new VerificationResult;
        $count = 0;

        /** @var Checkpoint|null $previous */
        $previous = null;

        /** @var Checkpoint $checkpoint */
        foreach (
            Checkpoint::query()
                ->where('stream', $this->stream)
                ->orderBy('created_at')
                ->orderBy('id')
                ->cursor() as $checkpoint
        ) {
            // 1. Signature (shared 1.10 path + legacy fallback).
            $signatureFailure = $this->checkpointSignatureFailure($checkpoint, $this->keyRing, $unusable);

            if ($signatureFailure !== null) {
                $result->fail($signatureFailure, $checkpoint->id, detail: $unusable?->getMessage());

                return $result;
            }

            // 2. chain_hash must equal the head entry's chain_hash.
            $headChain = $checkpoint->head_id === null
                ? null
                : Chronicle::newEntryQuery()->where('stream', $this->stream)->whereKey($checkpoint->head_id)->value('chain_hash');

            if (! is_string($headChain) || ! hash_equals($headChain, $checkpoint->chain_hash)) {
                $result->fail(VerificationFailure::CheckpointHeadMismatch->value, $checkpoint->id);

                return $result;
            }

            // 3. previous_checkpoint_id linkage.
            if ($checkpoint->previous_checkpoint_id !== $previous?->id) {
                $result->fail(VerificationFailure::CheckpointChainBroken->value, $checkpoint->id);

                return $result;
            }

            // 4. entry_count strictly increasing along the chain.
            if ($previous !== null && (int) $checkpoint->entry_count <= (int) $previous->entry_count) {
                $result->fail(VerificationFailure::CheckpointChainBroken->value, $checkpoint->id);

                return $result;
            }

            $previous = $checkpoint;
            $count++;

            if ($onProgress) {
                $onProgress($count);
            }
        }

        $result->success($count);

        return $result;
    }
}
