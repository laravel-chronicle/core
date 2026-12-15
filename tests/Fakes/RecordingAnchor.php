<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Anchoring\CheckpointDigest;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\IndexedAnchorProvider;
use RuntimeException;

/**
 * An anchor provider that keeps its own record outside the database, like an
 * S3 Object Lock bucket: digests by checkpoint id, which the database can't
 * change.
 */
final class RecordingAnchor implements IndexedAnchorProvider
{
    /** @var array<string, string> */
    public static array $record = [];

    public static bool $unreadable = false;

    public static bool $unlistable = false;

    public static int $listings = 0;

    public static function reset(): void
    {
        self::$record = [];
        self::$unreadable = false;
        self::$unlistable = false;
        self::$listings = 0;
    }

    public function name(): string
    {
        return 'recording';
    }

    public function anchor(Checkpoint $checkpoint): AnchorReceipt
    {
        self::$record[$checkpoint->id] = CheckpointDigest::for($checkpoint);

        return new AnchorReceipt('recording', $checkpoint->id, null, now()->toImmutable());
    }

    public function verify(Checkpoint $checkpoint, AnchorReceipt $receipt): bool
    {
        return $this->verifyStored($checkpoint) === true;
    }

    public function verifyStored(Checkpoint $checkpoint): ?bool
    {
        if (self::$unreadable) {
            return false;
        }

        if (! isset(self::$record[$checkpoint->id])) {
            return null;
        }

        return hash_equals(self::$record[$checkpoint->id], CheckpointDigest::for($checkpoint));
    }

    public function anchoredCheckpointIds(): iterable
    {
        self::$listings++;

        if (self::$unlistable) {
            throw new RuntimeException('The record can not be read.');
        }

        yield from array_keys(self::$record);
    }
}
