<?php

declare(strict_types=1);

namespace Chronicle\Doctor\Checks;

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\DoctorCheck;
use Chronicle\Doctor\CommandSchedule;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\LedgerSchema;
use Chronicle\Doctor\LedgerStreams;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Streams\StreamName;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Whether checkpoints are made: no entry has waited for one for too long. The
 * schedule only counts while there are no entries to tell from.
 *
 * @internal
 */
final readonly class CheckpointsCheck implements DoctorCheck
{
    public function __construct(
        protected LedgerSchema $schema,
        protected LedgerStreams $streams,
        protected CommandSchedule $schedule,
        protected int $maxAgeDays,
    ) {
        //
    }

    public function group(): string
    {
        return 'Checkpoints';
    }

    public function run(): iterable
    {
        if (! $this->schema->isComplete()) {
            return [DoctorResult::skipped('Not checked, because of the database failure')];
        }

        $streams = $this->streams->withEntries();

        if ($streams === []) {
            return [$this->schedule->has('chronicle:checkpoint')
                ? DoctorResult::ok('No entries yet, and chronicle:checkpoint is in the schedule')
                : DoctorResult::warning(
                    'No entries yet, and chronicle:checkpoint is not in the schedule',
                    'Schedule it, for example daily, unless you run it in another way.',
                )];
        }

        $toBackfill = $this->checkpointsToBackfill();
        $results = [];

        if ($toBackfill !== []) {
            $count = array_sum($toBackfill);

            $results[] = DoctorResult::warning(
                ($count === 1 ? '1 checkpoint from before 1.11 is' : "$count checkpoints from before 1.11 are").' not backfilled',
                'Run php artisan chronicle:checkpoints:backfill.',
            );
        }

        // The backfill may be what gives their entries a checkpoint.
        array_push($results, ...$this->waiting(array_values(array_diff($streams, array_keys($toBackfill)))));

        return $results === []
            ? [DoctorResult::ok("No entry has waited longer than {$this->days($this->maxAgeDays)} for a checkpoint")]
            : $results;
    }

    /**
     * How many checkpoints chronicle:checkpoints:backfill would fill, by
     * stream. It skips one whose last entry was pruned, so that is left out.
     *
     * @return array<string, int>
     */
    protected function checkpointsToBackfill(): array
    {
        $counts = [];

        $checkpoints = Checkpoint::query()
            ->whereNull('head_id')
            ->whereIn('chain_hash', Chronicle::newEntryQuery()->select('chain_hash'))
            ->get(['id', 'stream']);

        foreach ($checkpoints as $checkpoint) {
            $counts[$checkpoint->stream] = ($counts[$checkpoint->stream] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @param  list<string>  $streams
     * @return list<DoctorResult>
     */
    protected function waiting(array $streams): array
    {
        $limit = now()->subDays($this->maxAgeDays);
        $since = [];

        foreach ($streams as $stream) {
            $oldest = $this->withoutCheckpoint($stream)->orderBy('sequence')->first(['id', 'created_at']);

            if ($oldest !== null && $oldest->created_at->lt($limit)) {
                $since[$stream] = $oldest->created_at;
            }
        }

        asort($since);
        $results = [];

        foreach (array_slice($since, 0, LedgerStreams::NAMED, true) as $stream => $date) {
            $stream = (string) $stream;
            $count = $this->withoutCheckpoint($stream)->count();

            $results[] = DoctorResult::warning(
                ($count === 1 ? '1 entry' : "$count entries")." of the $stream stream ".($count === 1 ? 'has' : 'have')
                    .' waited for a checkpoint for '.$this->days((int) $date->diffInDays(now())),
                $this->fix(StreamName::isDefault($stream)),
            );
        }

        $more = count($since) - LedgerStreams::NAMED;

        if ($more > 0) {
            $results[] = DoctorResult::warning(
                "Entries of $more more ".Str::plural('stream', $more)." have waited longer than {$this->days($this->maxAgeDays)}",
                $this->fix(defaultStream: false),
            );
        }

        return $results;
    }

    /**
     * The entries of the stream after its newest checkpoint. Read from the
     * last entry of that checkpoint on, not from the start of the ledger.
     *
     * @return Builder<Entry>
     */
    protected function withoutCheckpoint(string $stream): Builder
    {
        $newest = Checkpoint::query()
            ->where('stream', $stream)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first(['chain_hash']);

        // Gone when it was pruned; what is left then comes after it, or is held.
        $head = $newest === null ? null : Chronicle::newEntryQuery()
            ->where('stream', $stream)
            ->where('chain_hash', $newest->chain_hash)
            ->first(['id', 'sequence']);

        return Chronicle::newEntryQuery()
            ->where('stream', $stream)
            ->when($head !== null, fn (Builder $query) => $query->where('sequence', '>', $head?->sequence))
            ->whereNull('checkpoint_id');
    }

    protected function fix(bool $defaultStream): string
    {
        return 'Schedule chronicle:checkpoint'.($defaultStream ? '' : ' --all-streams').', or check that the scheduler runs.';
    }

    protected function days(int $days): string
    {
        return $days.' '.Str::plural('day', $days);
    }
}
