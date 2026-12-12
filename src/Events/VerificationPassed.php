<?php

declare(strict_types=1);

namespace Chronicle\Events;

use Chronicle\Verification\VerificationScope;

/**
 * Fired after a verification of a stream of the ledger, or of one entry, passed.
 *
 * An exception thrown by a listener is reported, not thrown: it changes
 * neither the result nor the exit code of the verification.
 */
readonly class VerificationPassed
{
    /**
     * @param  int  $checked  Entries checked; checkpoints, for `checkpoints-only`
     * @param  int|null  $fromSequence  First sequence in the range that was read, null when no entry was
     * @param  int|null  $toSequence  Last sequence in that range
     * @param  string|null  $runId  The recorded VerificationRun, null outside `chronicle:verify`
     */
    public function __construct(
        public VerificationScope $scope,
        public string $stream,
        public int $checked,
        public ?int $fromSequence,
        public ?int $toSequence,
        public ?string $runId = null,
    ) {
        //
    }
}
