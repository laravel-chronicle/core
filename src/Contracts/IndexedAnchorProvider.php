<?php

declare(strict_types=1);

namespace Chronicle\Contracts;

use Chronicle\Checkpoints\Checkpoint;
use Throwable;

/**
 * An anchor provider that keeps its own record of what it anchored, outside
 * the database and out of reach of whoever can write to it, such as an S3
 * Object Lock bucket.
 *
 * AnchorVerifier checks such a provider from that record, by checkpoint id,
 * and ignores its anchor rows: rows can be set to failed or deleted. It also
 * lists the record, and fails on an anchor whose checkpoint is gone.
 *
 * A provider implements this only when its record can't lose an anchor: the
 * absence of one has to mean it was never written.
 */
interface IndexedAnchorProvider extends AnchorProvider
{
    /**
     * Verify the anchor the record holds for this checkpoint, found by its id.
     *
     * @return bool|null null when the record holds no anchor for it; false when
     *                   the anchor does not verify, or when the record can't be read
     */
    public function verifyStored(Checkpoint $checkpoint): ?bool;

    /**
     * The id of every checkpoint the record holds an anchor for.
     *
     * @return iterable<string>
     *
     * @throws Throwable when the record can't be listed
     */
    public function anchoredCheckpointIds(): iterable;
}
