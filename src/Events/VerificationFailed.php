<?php

declare(strict_types=1);

namespace Chronicle\Events;

use Chronicle\Verification\VerificationFailure;
use Chronicle\Verification\VerificationScope;

/**
 * Fired after a verification of a stream of the ledger, or of one entry, failed.
 *
 * It stopped either at an entry ($entryId, and its $sequence in the stream) or
 * at a checkpoint ($checkpointId). Both are null when nothing is left to point
 * at, such as a segment whose entries were all deleted.
 *
 * An exception thrown by a listener is reported, not thrown: it changes
 * neither the result nor the exit code of the verification.
 */
readonly class VerificationFailed
{
    /**
     * @param  string|null  $stream  Null for an entry id that does not exist
     * @param  string  $failureCode  A value of {@see VerificationFailure}
     * @param  int|null  $fromSequence  Sequence of the first entry that was read, null when none was
     * @param  int|null  $toSequence  Last sequence in the range, which a failure stops short of
     * @param  string|null  $runId  The recorded VerificationRun, null outside `chronicle:verify`
     */
    public function __construct(
        public VerificationScope $scope,
        public ?string $stream,
        public string $failureCode,
        public ?string $entryId,
        public ?int $sequence,
        public ?string $checkpointId,
        public ?int $fromSequence,
        public ?int $toSequence,
        public ?string $runId = null,
    ) {
        //
    }
}
