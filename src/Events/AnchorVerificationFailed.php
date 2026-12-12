<?php

declare(strict_types=1);

namespace Chronicle\Events;

use Chronicle\Verification\AnchorFailure;
use Chronicle\Verification\VerificationFailure;

/**
 * Fired after a verification of checkpoint anchors failed.
 *
 * `chronicle:anchor:verify` checks every anchor and lists all that failed.
 * `chronicle:verify --anchors` and AnchorVerifier stop at the first one.
 *
 * An exception thrown by a listener is reported, not thrown: it changes
 * neither the result nor the exit code of the verification.
 */
readonly class AnchorVerificationFailed
{
    /**
     * @param  string  $failureCode  A value of {@see VerificationFailure}
     * @param  list<AnchorFailure>  $failures
     */
    public function __construct(
        public string $failureCode,
        public array $failures,
    ) {
        //
    }
}
