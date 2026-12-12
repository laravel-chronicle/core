<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\AnchorProvider;
use RuntimeException;

/**
 * A provider that does not verify the anchor it is asked about first, and
 * times out from then on. Set $asked to 0 before using it.
 */
final class FlakyAnchor implements AnchorProvider
{
    public static int $asked = 0;

    public function name(): string
    {
        return 'null';
    }

    public function anchor(Checkpoint $checkpoint): AnchorReceipt
    {
        return new AnchorReceipt($this->name(), null, null, now()->toImmutable());
    }

    public function verify(Checkpoint $checkpoint, AnchorReceipt $receipt): bool
    {
        if (++self::$asked > 1) {
            throw new RuntimeException('timed out');
        }

        return false;
    }
}
