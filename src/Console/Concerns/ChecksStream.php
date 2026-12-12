<?php

declare(strict_types=1);

namespace Chronicle\Console\Concerns;

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Facades\Chronicle;
use Chronicle\Streams\StreamName;

/**
 * Refuses to work on a stream nothing was ever recorded in.
 *
 * A verification, export or report of such a stream is empty and reads as a
 * good one, when the name is misspelled or every entry is in other streams.
 */
trait ChecksStream
{
    /**
     * Why there is nothing to work on in the stream, or null when there is. A
     * ledger nothing was recorded in at all is fine as it is, and so is a
     * stream whose entries were all pruned: it stays in the registry.
     */
    protected function whyStreamIsMissing(string $stream): ?string
    {
        $known = Chronicle::streams();
        $isDefault = StreamName::isDefault($stream);

        if (in_array($stream, $known, true) || ($known === [] && $isDefault) || $this->streamHasRows($stream)) {
            return null;
        }

        return $isDefault
            ? sprintf('the default stream has no entries, and %d other stream(s) exist.', count($known))
            : "stream [$stream] does not exist. Names are case-sensitive.";
    }

    /**
     * Whether the stream has entries or checkpoints, for one that is missing
     * from the registry although it was written to.
     */
    private function streamHasRows(string $stream): bool
    {
        return Chronicle::newEntryQuery()->where('stream', $stream)->exists()
            || Checkpoint::query()->where('stream', $stream)->exists();
    }
}
