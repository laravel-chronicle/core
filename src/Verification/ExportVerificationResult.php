<?php

declare(strict_types=1);

namespace Chronicle\Verification;

/**
 * Result of verifying a Chronicle export dataset.
 */
final class ExportVerificationResult
{
    protected bool $valid;

    protected ?string $failure;

    protected ?int $entryCount;

    protected ?string $datasetHash;

    protected ?string $chainHead;

    protected ?string $stream;

    protected ?string $failureDetail = null;

    protected function __construct(
        bool $valid,
        ?string $failure = null,
        ?int $entryCount = null,
        ?string $datasetHash = null,
        ?string $chainHead = null,
        ?string $stream = null,
    ) {
        $this->stream = $stream;
        $this->valid = $valid;
        $this->failure = $failure;
        $this->entryCount = $entryCount;
        $this->datasetHash = $datasetHash;
        $this->chainHead = $chainHead;
    }

    public static function success(
        int $entryCount,
        string $datasetHash,
        ?string $chainHead,
        string $stream = 'default',
    ): ExportVerificationResult {
        return new ExportVerificationResult(
            valid: true,
            failure: null,
            entryCount: $entryCount,
            datasetHash: $datasetHash,
            chainHead: $chainHead,
            stream: $stream,
        );
    }

    public static function failure(string $reason, ?string $detail = null): ExportVerificationResult
    {
        $result = new ExportVerificationResult(valid: false, failure: $reason);
        $result->failureDetail = $detail;

        return $result;
    }

    public function isValid(): bool
    {
        return $this->valid;
    }

    public function failureCode(): ?string
    {
        return $this->failure;
    }

    /**
     * What more is known about the failure, null when nothing is. For
     * `key_unusable`, which key it is and why it cannot be used.
     */
    public function failureDetail(): ?string
    {
        return $this->failureDetail;
    }

    public function entryCount(): ?int
    {
        return $this->entryCount;
    }

    public function datasetHash(): ?string
    {
        return $this->datasetHash;
    }

    public function chainHead(): ?string
    {
        return $this->chainHead;
    }

    /**
     * The stream the verified export holds, null when verification failed.
     */
    public function stream(): ?string
    {
        return $this->stream;
    }
}
