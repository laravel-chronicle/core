<?php

declare(strict_types=1);

namespace Chronicle\Events;

use Chronicle\Verification\VerificationFailure;

/**
 * Fired after the verification of an export failed.
 *
 * An exception thrown by a listener is reported, not thrown: it changes
 * neither the result nor the exit code of the verification.
 */
readonly class ExportVerificationFailed
{
    /**
     * @param  string  $path  The directory that was verified, as it was given
     * @param  string  $failureCode  A value of {@see VerificationFailure}
     */
    public function __construct(
        public string $path,
        public string $failureCode,
    ) {
        //
    }
}
