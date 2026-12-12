<?php

declare(strict_types=1);

namespace Chronicle\Events;

/**
 * Fired after the verification of an export passed.
 *
 * An exception thrown by a listener is reported, not thrown: it changes
 * neither the result nor the exit code of the verification.
 */
readonly class ExportVerificationPassed
{
    /**
     * @param  string  $path  The directory that was verified, as it was given
     * @param  string|null  $chainHead  Null for an export without entries
     */
    public function __construct(
        public string $path,
        public string $stream,
        public int $entryCount,
        public string $datasetHash,
        public ?string $chainHead,
    ) {
        //
    }
}
