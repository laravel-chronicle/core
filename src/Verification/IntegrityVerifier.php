<?php

declare(strict_types=1);

namespace Chronicle\Verification;

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Entry\Entry;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Facades\Chronicle;
use Chronicle\Hashing\ChainHasher;
use Chronicle\Signing\KeyRing;
use Chronicle\Streams\StreamName;
use Chronicle\Streams\StreamSchema;
use Chronicle\Support\CanonicalPayloadSerializer;
use InvalidArgumentException;
use JsonException;

/**
 * Verifies the full ledger (or a bounded segment) hash chain and checkpoint signatures.
 *
 * Verifies the default stream, the chain of a ledger without streams. Use
 * forStream() to verify another stream: every stream is an independent chain,
 * so one stream's failure says nothing about the others.
 *
 * Every verification fires VerificationPassed or VerificationFailed, unless
 * the verifier comes from withoutEvents().
 */
final class IntegrityVerifier
{
    use ComparesEntryColumns, FiresVerificationEvents, VerifiesCheckpointSignature;

    protected CanonicalPayloadSerializer $serializer;

    protected ChainHasher $chainHasher;

    protected KeyRing $keyRing;

    protected string $stream = StreamName::DEFAULT;

    public function __construct(
        CanonicalPayloadSerializer $serializer,
        ChainHasher $chainHasher,
        KeyRing $keyRing
    ) {
        $this->serializer = $serializer;
        $this->chainHasher = $chainHasher;
        $this->keyRing = $keyRing;
    }

    /**
     * A verifier for another stream. The verifier it is called on is unchanged.
     *
     * @throws InvalidStreamException
     */
    public function forStream(string $stream): static
    {
        $verifier = $this->copy();
        $verifier->stream = StreamName::validate($stream);

        return $verifier;
    }

    /**
     * The stream this verifier checks.
     */
    public function stream(): string
    {
        return $this->stream;
    }

    /**
     * Verify the entire stream (the whole ledger, for the default stream).
     *
     * @param  callable(int $processed): void|null  $onProgress
     *
     * @throws JsonException
     */
    public function verify(?callable $onProgress = null): VerificationResult
    {
        StreamSchema::assertReadable();

        return $this->verifyWhole($onProgress);
    }

    /**
     * @param  callable(int $processed): void|null  $onProgress
     *
     * @throws JsonException
     */
    protected function verifyWhole(?callable $onProgress): VerificationResult
    {
        return $this->announce(
            $this->walk(previousChain: ChainHasher::genesis($this->stream), afterSequence: 0, onProgress: $onProgress),
            VerificationScope::Full,
        );
    }

    /**
     * Verify the ledger starting from a known-good checkpoint, for ledgers whose
     * earlier history has been pruned. The checkpoint's signature is verified first;
     * its chain_hash seeds the walk and only entries after it are checked.
     *
     * @param  callable(int $processed): void|null  $onProgress
     *
     * @throws JsonException
     */
    public function verifyFrom(Checkpoint $checkpoint, ?callable $onProgress = null): VerificationResult
    {
        StreamSchema::assertReadable();

        return $this->announce($this->walkFrom($checkpoint, $onProgress), VerificationScope::FromCheckpoint);
    }

    /**
     * @param  callable(int $processed): void|null  $onProgress
     *
     * @throws JsonException
     */
    protected function walkFrom(Checkpoint $checkpoint, ?callable $onProgress): VerificationResult
    {
        $result = new VerificationResult;

        if (($checkpoint->stream ?? StreamName::DEFAULT) !== $this->stream) {
            $result->fail(VerificationFailure::StreamMismatch->value, $checkpoint->id);

            return $result;
        }

        $signatureFailure = $this->checkpointSignatureFailure($checkpoint, $this->keyRing, $unusable);

        if ($signatureFailure !== null) {
            $result->fail($signatureFailure, $checkpoint->id, detail: $unusable?->getMessage());

            return $result;
        }

        $afterSequence = Chronicle::newEntryQuery()
            ->where('stream', $this->stream)
            ->where('chain_hash', $checkpoint->chain_hash)
            ->value('sequence');

        return $this->walk(
            previousChain: $checkpoint->chain_hash,
            afterSequence: is_numeric($afterSequence) ? (int) $afterSequence : 0,
            onProgress: $onProgress,
        );
    }

    /**
     * Verify everything the stream still holds. On a stream that was not pruned
     * this is verify(). On a pruned one the entries up to the oldest checkpoint
     * left have to end at the chain hash it signed, and those after it are
     * walked as usual.
     *
     * The first entry after the last gap has no previous entry left to tie it
     * to the chain, and neither do entries a legal hold kept in front of the
     * gap: only their own hash is checked. The result covers what the chain
     * binds, from the entry after that one, and fromSequence() says where.
     *
     * It fails as verify() does when no checkpoint is left to hold the entries
     * against. When nothing is left after the first entry after the gap, as on
     * a quiet stream pruned to its checkpoint head, it fails with nothing_bound
     * at that entry: nothing the chain binds can be verified before the next
     * entry is recorded. It is still a failure: nothing was verified.
     *
     * Nothing records a prune, so entries deleted from the front of a stream
     * pass as pruned: use verify() where the whole stream has to be there.
     *
     * @param  callable(int $processed): void|null  $onProgress  Only called when nothing was pruned
     *
     * @throws JsonException
     */
    public function verifyRetained(?callable $onProgress = null): VerificationResult
    {
        StreamSchema::assertReadable();

        $pruned = new PrunedStream($this->stream);
        $completeFrom = $pruned->completeFrom();
        $checkpoint = $completeFrom === null ? null : $pruned->oldestCheckpointFrom($completeFrom);

        if ($completeFrom === null || $checkpoint === null) {
            return $this->verifyWhole($onProgress);
        }

        $walked = $this->walkRemaining($checkpoint, $completeFrom);
        $through = (int) $walked->toSequence();

        if ($walked->isValid() && $through <= $completeFrom) {
            // Nothing after the first entry after the gap: nothing the chain
            // binds is left to verify, so nothing was verified.
            $nothing = new VerificationResult;
            $nothing->fail(
                VerificationFailure::NothingBound->value,
                Chronicle::newEntryQuery()->where('stream', $this->stream)->where('sequence', $completeFrom)->firstOrFail(['id'])->id,
                $completeFrom,
            );

            return $this->announce($nothing, VerificationScope::FromCheckpoint);
        }

        if ($walked->isValid()) {
            // After the first entry left nothing may be missing, so the count is the span.
            $walked = new VerificationResult;
            $walked->covering($completeFrom + 1, $through);
            $walked->success($through - $completeFrom);
        }

        return $this->announce($walked, VerificationScope::FromCheckpoint);
    }

    /**
     * Verify everything that is left of a pruned stream: the entries up to the
     * checkpoint have to end at the chain hash it signed, then those after it
     * are verified as in verifyFrom().
     *
     * The entry after a gap cannot be tied to the one before it, which is gone.
     * Gaps are accepted up to $completeFrom only.
     *
     * @param  Checkpoint  $checkpoint  The oldest one whose last entry is still there
     * @param  int  $completeFrom  The sequence from which no entry may be missing
     *
     * @throws JsonException
     */
    protected function walkRemaining(Checkpoint $checkpoint, int $completeFrom): VerificationResult
    {
        $after = $this->walkFrom($checkpoint, null);

        // Its signature first: it is what the entries before it are held against.
        if ($after->hasFailed() && $after->failureSequence() === null) {
            return $after;
        }

        $before = $this->walk(
            previousChain: ChainHasher::genesis($this->stream),
            afterSequence: 0,
            onProgress: null,
            throughSequence: (int) Chronicle::newEntryQuery()
                ->where('stream', $this->stream)
                ->where('chain_hash', $checkpoint->chain_hash)
                ->firstOrFail(['sequence'])
                ->sequence,
            expectedEndingChain: $checkpoint->chain_hash,
            completeFrom: $completeFrom,
        );

        if ($before->hasFailed() || $after->hasFailed()) {
            return $before->hasFailed() ? $before : $after;
        }

        $result = new VerificationResult;
        $result->covering((int) $before->fromSequence(), $after->toSequence() ?? (int) $before->toSequence());
        $result->success($before->checked() + $after->checked());

        return $result;
    }

    /**
     * Verify a bounded segment of the ledger: entries with sequence in
     * (afterSequence, throughSequence), recomputed from a trusted starting
     * chain hash and required to end exactly at $expectedEndingChain. Reuses the
     * same payload/column/chain checks as full verification.
     *
     * @param  callable(int $processed): void|null  $onProgress
     *
     * @throws JsonException
     */
    public function verifySegment(
        string $previousChain,
        int $afterSequence,
        int $throughSequence,
        string $expectedEndingChain,
        ?callable $onProgress = null,
    ): VerificationResult {
        StreamSchema::assertReadable();

        return $this->announce($this->walk(
            previousChain: $previousChain,
            afterSequence: $afterSequence,
            onProgress: $onProgress,
            throughSequence: $throughSequence,
            expectedEndingChain: $expectedEndingChain,
        ), VerificationScope::Segment);
    }

    /**
     * Verify an arbitrary entry range [fromSequence, toSequence] without the
     * caller deriving checkpoint bounds. Trust stays anchored on signed
     * checkpoints: the enclosing signed checkpoints around the range are
     * resolved, their signatures verified, and the trusted previousChain /
     * expectedEndingChain are derived from them before delegating to
     * verifySegment.
     *
     * - Range inside a single checkpoint segment or spanning several: bounded
     *   by the enclosing signed checkpoints.
     * - Range starting at or before the first checkpoint: previousChain is
     *   GENESIS (recomputed from the start of the ledger).
     * - Range extending past the last checkpoint (unanchored tail): there is no
     *   trailing-signed anchor, so the tail is recomputed from the last
     *   enclosing signed checkpoint to the head via verifyFrom() (or verify()
     *   from genesis when no checkpoint encloses the start). This carries the
     *   same trust as chronicle:verify --since-last-checkpoint.
     *
     * @param  callable(int $processed): void|null  $onProgress
     *
     * @throws JsonException
     */
    public function verifyEntryRange(
        int $fromSequence,
        int $toSequence,
        ?callable $onProgress = null,
    ): VerificationResult {
        if ($fromSequence < 1 || $toSequence < $fromSequence) {
            throw new InvalidArgumentException(
                "Invalid entry range [$fromSequence, $toSequence]: require 1 <= fromSequence <= toSequence."
            );
        }

        StreamSchema::assertReadable();

        return $this->announce($this->walkRange($fromSequence, $toSequence, $onProgress), VerificationScope::EntryRange);
    }

    /**
     * @param  callable(int $processed): void|null  $onProgress
     *
     * @throws JsonException
     */
    protected function walkRange(int $fromSequence, int $toSequence, ?callable $onProgress): VerificationResult
    {
        $result = new VerificationResult;
        $resolver = new EnclosingCheckpointResolver($this->stream);

        $startCheckpoint = $resolver->start($fromSequence);

        // The start anchor's head is excluded from the segment walk, so its
        // signature must be verified here (the walk never re-checks it).
        if ($startCheckpoint !== null) {
            $startFailure = $this->checkpointSignatureFailure($startCheckpoint, $this->keyRing, $unusable);

            if ($startFailure !== null) {
                $result->fail($startFailure, $startCheckpoint->id, detail: $unusable?->getMessage());

                return $result;
            }
        }

        $previousChain = $startCheckpoint->chain_hash ?? ChainHasher::genesis($this->stream);
        $afterSequence = $startCheckpoint !== null
            ? ($resolver->headSequence($startCheckpoint) ?? 0)
            : 0;

        $endCheckpoint = $resolver->end($toSequence);

        // Unanchored tail: no trailing signed checkpoint at or beyond toSequence.
        // Recompute from the last enclosing signed checkpoint to the head.
        if ($endCheckpoint === null) {
            return $startCheckpoint !== null
                ? $this->walkFrom($startCheckpoint, $onProgress)
                : $this->walk(previousChain: $previousChain, afterSequence: 0, onProgress: $onProgress);
        }

        $endFailure = $this->checkpointSignatureFailure($endCheckpoint, $this->keyRing, $unusable);

        if ($endFailure !== null) {
            $result->fail($endFailure, $endCheckpoint->id, detail: $unusable?->getMessage());

            return $result;
        }

        $throughSequence = $resolver->headSequence($endCheckpoint);

        if ($throughSequence === null) {
            $result->fail(VerificationFailure::CheckpointMissing->value, $endCheckpoint->id);

            return $result;
        }

        // Defense in depth: the signed anchors MUST actually enclose [from, to].
        // head_id is not signed, so a tamperer could mis-point it; if the
        // derived bounds do not cover the request, fail closed rather than
        // verify a narrower span.
        if ($afterSequence >= $fromSequence || $throughSequence < $toSequence) {
            $result->fail(VerificationFailure::SegmentDiscontinuous->value, $endCheckpoint->id);

            return $result;
        }

        return $this->walk(
            previousChain: $previousChain,
            afterSequence: $afterSequence,
            onProgress: $onProgress,
            throughSequence: $throughSequence,
            expectedEndingChain: $endCheckpoint->chain_hash,
        );
    }

    /**
     * Fire the event of a finished verification and hand its result back.
     */
    protected function announce(VerificationResult $result, VerificationScope $scope): VerificationResult
    {
        $this->fire(VerificationEvents::forResult($result, $scope, $this->stream));

        return $result;
    }

    /**
     * @param  callable(int $processed): void|null  $onProgress
     * @param  int  $completeFrom  Entries may be missing before this sequence
     *
     * @throws JsonException
     */
    protected function walk(
        string $previousChain,
        int $afterSequence,
        ?callable $onProgress,
        ?int $throughSequence = null,
        ?string $expectedEndingChain = null,
        int $completeFrom = 0,
    ): VerificationResult {
        $count = 0;
        $result = new VerificationResult;

        /** @var array<string, bool> $verifiedCheckpoints */
        $verifiedCheckpoints = [];

        $lastEntryId = '';
        $lastSequence = null;

        $entries = Chronicle::newEntryQuery()
            ->where('stream', $this->stream)
            ->where('sequence', '>', $afterSequence);
        if ($throughSequence === null) {
            $head = (clone $entries)->orderByDesc('sequence')->first(['sequence', 'chain_hash']);
            $throughSequence = (int) ($head->sequence ?? $afterSequence);
            $expectedEndingChain = $head?->chain_hash;
        }

        /** @var Entry $entry */
        foreach ($entries->where('sequence', '<=', $throughSequence)->lazyById(1000, 'sequence') as $entry) {
            // Some connections return numbers as strings.
            $sequence = (int) $entry->sequence;

            // From the first entry that is there: earlier ones can be pruned.
            if ($lastSequence === null) {
                $result->covering($sequence, $throughSequence);
            }

            // Payload verification
            $canonical = $this->serializer->serialize($entry->payload);
            $payloadHash = hash('sha256', $canonical);

            if (! hash_equals($payloadHash, (string) $entry->payload_hash)) {
                $result->fail(VerificationFailure::PayloadHashMismatch->value, $entry->id, $sequence);

                return $result;
            }

            // Column / payload divergence (Task 2)
            if (! $this->columnsMatchPayload($entry, $entry->payload, $this->serializer)) {
                $result->fail(VerificationFailure::ColumnPayloadDivergence->value, $entry->id, $sequence);

                return $result;
            }

            // Chain verification. After a gap left by pruning there is nothing
            // to compute it from; the entries that follow build on it.
            $afterGap = $sequence <= $completeFrom && $sequence !== ($lastSequence ?? $afterSequence) + 1;
            $expectedChain = $this->chainHasher->hash($previousChain, $payloadHash);

            if (! $afterGap && ! hash_equals($expectedChain, (string) $entry->chain_hash)) {
                $result->fail(VerificationFailure::ChainHashMismatch->value, $entry->id, $sequence);

                return $result;
            }

            // Checkpoint verification - each unique checkpoint is fetched and verified once
            if ($entry->checkpoint_id && ! isset($verifiedCheckpoints[$entry->checkpoint_id])) {
                $checkpoint = Checkpoint::find($entry->checkpoint_id);

                if (! $checkpoint) {
                    $result->fail(VerificationFailure::CheckpointMissing->value, $entry->id, $sequence);

                    return $result;
                }

                if (($checkpoint->stream ?? StreamName::DEFAULT) !== $this->stream) {
                    $result->fail(VerificationFailure::StreamMismatch->value, $entry->id, $sequence);

                    return $result;
                }

                $signatureFailure = $this->checkpointSignatureFailure($checkpoint, $this->keyRing, $unusable);

                if ($signatureFailure !== null) {
                    $result->fail($signatureFailure, $entry->id, $sequence, $unusable?->getMessage());

                    return $result;
                }

                $verifiedCheckpoints[$entry->checkpoint_id] = true;
            }

            $previousChain = $entry->chain_hash;
            $count++;
            $lastEntryId = $entry->id;
            $lastSequence = $sequence;

            if ($onProgress) {
                $onProgress($count);
            }
        }

        if ($expectedEndingChain !== null && ! hash_equals($previousChain, $expectedEndingChain)) {
            $result->fail(VerificationFailure::SegmentDiscontinuous->value, $lastEntryId, $lastSequence);

            return $result;
        }

        $result->success($count);

        return $result;
    }
}
