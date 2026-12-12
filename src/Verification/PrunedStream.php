<?php

declare(strict_types=1);

namespace Chronicle\Verification;

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Lifecycle\LegalHold;
use Chronicle\Support\MorphTypes;
use Illuminate\Database\Eloquent\Builder;

/**
 * What pruning left of a stream. Pruning takes entries from the front and
 * leaves no record of it, so this reads the gaps: those before the first entry
 * and between entries under a legal hold, which pruning spares. A gap anywhere
 * else is not put down to pruning.
 *
 * @internal
 */
final readonly class PrunedStream
{
    public function __construct(
        protected string $stream,
    ) {
        //
    }

    /**
     * The sequence from which the stream has to be complete: the entry after
     * the last gap pruning can have left. Null when it left none.
     */
    public function completeFrom(): ?int
    {
        $completeFrom = null;
        $expected = 1;

        /** @var Entry $entry */
        foreach (Chronicle::newEntryQuery()->where('stream', $this->stream)->lazyById(1000, 'sequence') as $entry) {
            $sequence = (int) $entry->sequence;

            if ($sequence !== $expected) {
                $completeFrom = $sequence;
            }

            if (! $this->wasHeld($entry)) {
                break;
            }

            $expected = $sequence + 1;
        }

        return $completeFrom;
    }

    /**
     * The oldest checkpoint whose last entry is still there, at or after a sequence.
     */
    public function oldestCheckpointFrom(int $sequence): ?Checkpoint
    {
        $checkpoints = Checkpoint::query()->where('stream', $this->stream);

        $chainHash = Chronicle::newEntryQuery()
            ->where('stream', $this->stream)
            ->where('sequence', '>=', $sequence)
            ->whereIn('chain_hash', (clone $checkpoints)->select('chain_hash'))
            ->orderBy('sequence')
            ->value('chain_hash');

        return $chainHash === null ? null : $checkpoints->where('chain_hash', $chainHash)->orderBy('created_at')->orderBy('id')->first();
    }

    /**
     * Whether the entry is or was under a hold. Released ones count: the
     * entries around it can have been pruned while the hold was in place.
     */
    protected function wasHeld(Entry $entry): bool
    {
        if ($entry->subject_type === null) {
            return false;
        }

        return LegalHold::query()
            ->whereIn('subject_type', MorphTypes::variants($entry->subject_type))
            ->where('subject_id', $entry->subject_id)
            ->where(fn (Builder $scope) => $scope->whereNull('stream')->orWhere('stream', $this->stream))
            ->exists();
    }
}
