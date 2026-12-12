<?php

declare(strict_types=1);

namespace Chronicle\Verification;

/**
 * Represents the outcome of a Chronicle ledger
 * integrity verification process.
 *
 * This object contains information about whether the
 * ledger is valid and, if not, where corruption begins.
 */
final class VerificationResult
{
    /**
     * Whether the ledger passed verification.
     */
    protected bool $valid = true;

    /**
     * Type of integrity failure.
     */
    protected ?string $failureType = null;

    /**
     * Entry ID where corruption begins.
     */
    protected ?string $entryId = null;

    /**
     * Sequence of that entry in its stream, null when the ID is a checkpoint's.
     */
    protected ?int $failureSequence = null;

    /**
     * The anchor an anchor verification failed at.
     */
    protected ?AnchorFailure $anchorFailure = null;

    /**
     * Number of entries successfully verified.
     */
    protected int $checked = 0;

    /**
     * The sequences in scope, null when no entry was.
     */
    protected ?int $fromSequence = null;

    protected ?int $toSequence = null;

    /**
     * Mark verification as failed, at an entry when its sequence is given and
     * at a checkpoint otherwise.
     */
    public function fail(string $type, string $entryId, ?int $sequence = null): void
    {
        $this->valid = false;
        $this->failureType = $type;
        $this->entryId = $entryId;
        $this->failureSequence = $sequence;
    }

    /**
     * Mark an anchor verification as failed, at the checkpoint of the anchor.
     */
    public function failAnchor(AnchorFailure $failure): void
    {
        $this->fail(VerificationFailure::AnchorInvalid->value, $failure->checkpointId);
        $this->anchorFailure = $failure;
    }

    /**
     * Set the sequences the verification covers.
     */
    public function covering(int $from, int $to): void
    {
        $this->fromSequence = $from;
        $this->toSequence = $to;
    }

    /**
     * Mark verification as successful.
     */
    public function success(int $count): void
    {
        $this->checked = $count;
    }

    /**
     * Determine whether the ledger is valid.
     */
    public function isValid(): bool
    {
        return $this->valid;
    }

    /**
     * Determine whether verification failed.
     */
    public function hasFailed(): bool
    {
        return ! $this->valid;
    }

    /**
     * Return failure type.
     */
    public function failureType(): ?string
    {
        return $this->failureType;
    }

    /**
     * Entry (or checkpoint) where corruption begins.
     */
    public function entryId(): ?string
    {
        return $this->entryId;
    }

    /**
     * Sequence of that entry in its stream. Null when verification passed, or
     * stopped at a checkpoint.
     */
    public function failureSequence(): ?int
    {
        return $this->failureSequence;
    }

    /**
     * The anchor an anchor verification failed at, null otherwise.
     */
    public function anchorFailure(): ?AnchorFailure
    {
        return $this->anchorFailure;
    }

    /**
     * First sequence the verification covers. Null when it read no entries.
     */
    public function fromSequence(): ?int
    {
        return $this->fromSequence;
    }

    /**
     * Last sequence the verification covers. Null when it read no entries.
     */
    public function toSequence(): ?int
    {
        return $this->toSequence;
    }

    /**
     * Number of entries verified.
     */
    public function checked(): int
    {
        return $this->checked;
    }
}
