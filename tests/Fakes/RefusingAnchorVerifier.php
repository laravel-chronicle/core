<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Verification\AnchorVerifier;

/**
 * An anchor verifier extended by an application, with a check nothing passes.
 */
readonly class RefusingAnchorVerifier extends AnchorVerifier
{
    public function checkpointHasValidAnchor(Checkpoint $checkpoint): bool
    {
        return false;
    }
}
