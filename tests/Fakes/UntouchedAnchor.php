<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\AnchorProvider;
use RuntimeException;

/**
 * A provider that may be loaded and not used.
 */
final class UntouchedAnchor implements AnchorProvider
{
    public static int $calls = 0;

    public function name(): string
    {
        return 'untouched';
    }

    public function anchor(Checkpoint $checkpoint): AnchorReceipt
    {
        self::$calls++;

        throw new RuntimeException('Must not be used.');
    }

    public function verify(Checkpoint $checkpoint, AnchorReceipt $receipt): bool
    {
        self::$calls++;

        throw new RuntimeException('Must not be used.');
    }
}
