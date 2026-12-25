<?php

declare(strict_types=1);

namespace Chronicle\Console\Commands;

use Carbon\Carbon;
use Carbon\Exceptions\InvalidFormatException;
use Chronicle\Entry\Entry;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Facades\Chronicle;
use Chronicle\Lifecycle\LegalHold;
use Chronicle\Streams\StreamName;
use Chronicle\Support\MorphTypes;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Artisan command that prunes audit entries according to the configured retention policy.
 */
final class PruneCommand extends Command
{
    protected $signature = 'chronicle:prune
        {--older-than= : Delete entries older than N days}
        {--before= : Delete entries created before this date (Y-m-d)}
        {--stream= : Prune only this stream (default: every stream)}
        {--dry-run : Preview what would be deleted without deleting}
        {--force : Delete entries even if they are anchored by a checkpoint}';

    protected $description = 'Prune Chronicle audit entries by retention policy';

    public function handle(): int
    {
        $cutoff = $this->resolveCutoff();

        if ($cutoff === null) {
            return self::FAILURE;
        }

        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        /** @var string|null $stream */
        $stream = $this->option('stream');

        if ($stream !== null) {
            try {
                StreamName::validate($stream);
            } catch (InvalidStreamException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        $respectCheckpoints = Config::boolean('chronicle.prune.respect_checkpoints', true);

        if (! $force && $respectCheckpoints) {
            $anchored = Chronicle::newEntryQuery()
                ->when($stream !== null, fn (Builder $q) => $q->where('stream', $stream))
                ->where('created_at', '<', $cutoff)
                ->whereNotNull('checkpoint_id')
                ->count();

            if ($anchored > 0) {
                $this->error(
                    sprintf(
                        '%d entries in the prune range are anchored by a checkpoint. Use --force to override.',
                        $anchored
                    )
                );

                return self::FAILURE;
            }
        }

        $query = $this->buildPruneQuery($cutoff, $force, $respectCheckpoints, $stream);

        if (! $force && $respectCheckpoints) {
            $query->whereNull('checkpoint_id');
        }

        if ($dryRun) {
            /** @var object{count: int, oldest: string|null, newest: string|null}|null $preview */
            $preview = $this->buildPruneQuery($cutoff, $force, $respectCheckpoints, $stream)
                ->selectRaw('COUNT(*) as count, MIN(created_at) as oldest, MAX(created_at) as newest')
                ->first();

            $count = $preview->count ?? 0;
            $oldest = $preview->oldest ?? null;
            $newest = $preview->newest ?? null;

            $this->info(sprintf(
                '[dry run] Would prune %d entries (oldest: %s, newest: %s).',
                $count,
                $oldest ?? 'n/a',
                $newest ?? 'n/a',
            ));

            return self::SUCCESS;
        }

        $table = Config::string('chronicle.tables.entries', 'chronicle_entries');

        /** @var string|null $conn */
        $conn = Config::get('chronicle.connection');

        $this->warn('Pruning removes ledger history. After this, `IntegrityVerifier::verify()` (from genesis)');
        $this->warn('will no longer pass. Verify pruned ledgers from a boundary checkpoint via');
        $this->warn('`IntegrityVerifier::verifyFrom($checkpoint)`. Ensure a checkpoint anchors the prune boundary.');

        $deleted = 0;

        do {
            $ids = $this->buildPruneQuery($cutoff, $force, $respectCheckpoints, $stream)
                ->orderBy('id')
                ->limit(1000)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            DB::connection($conn)->table($table)->whereIn('id', $ids)->delete();
            $deleted += $ids->count();
        } while ($ids->count() === 1000);

        $this->info(sprintf('Pruned %d entries older than %s.', $deleted, $cutoff->toDateString()));

        return self::SUCCESS;
    }

    /**
     * The date before which entries are pruned, or null after an error is
     * printed. What gets pruned cannot be restored, so a value that is not
     * clear is refused, not guessed.
     */
    protected function resolveCutoff(): ?Carbon
    {
        $olderThan = $this->option('older-than');

        if ($olderThan !== null) {
            return $this->cutoffFromDays($olderThan, '--older-than');
        }

        if ($this->option('before') !== null) {
            /** @var string $before */
            $before = $this->option('before');

            return $this->cutoffFromDate($before);
        }

        $configured = Config::get('chronicle.prune.default_retention_days');

        if ($configured !== null) {
            return $this->cutoffFromDays($configured, 'chronicle.prune.default_retention_days');
        }

        $this->error('No retention target specified. Pass --older-than=N or --before=YYYY-MM-DD, or set chronicle.prune.default_retention_days in config.');

        return null;
    }

    private function cutoffFromDays(mixed $value, string $source): ?Carbon
    {
        // filter_var() reads true as 1, and env() returns true for "true".
        $days = is_bool($value)
            ? false
            : filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 36500]]);

        if (! is_int($days)) {
            $this->error("$source must be a whole number of days, from 1 to 36500.");

            return null;
        }

        return Carbon::now()->subDays($days);
    }

    private function cutoffFromDate(string $value): ?Carbon
    {
        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (InvalidFormatException) {
            $date = null;
        }

        // A day that does not exist, such as 2025-02-30, moves to the next month.
        if ($date === null || $date->format('Y-m-d') !== $value) {
            $this->error("Invalid date format for --before: \"$value\". Expected Y-m-d.");

            return null;
        }

        return $date;
    }

    /**
     * @return Builder<Entry>
     */
    protected function buildPruneQuery(Carbon $cutoff, bool $force, bool $respectCheckpoints, ?string $stream = null): Builder
    {
        $query = Chronicle::newEntryQuery()
            ->when($stream !== null, fn (Builder $q) => $q->where('stream', $stream))
            ->where('created_at', '<', $cutoff);

        if (! $force && $respectCheckpoints) {
            $query->whereNull('checkpoint_id');
        }

        $holdsTable = (new LegalHold)->getTable();
        $entryClass = Chronicle::entryModel();
        $entriesTable = (new $entryClass)->getTable();

        $query->whereNotExists(function (QueryBuilder $sub) use ($holdsTable, $entriesTable) {
            $sub->select(DB::raw(1))
                ->from($holdsTable)
                ->whereColumn($holdsTable.'.subject_type', $entriesTable.'.subject_type')
                ->whereColumn($holdsTable.'.subject_id', $entriesTable.'.subject_id')
                ->whereNull($holdsTable.'.released_at')
                // A hold on one stream protects that stream's entries only.
                ->where(function (QueryBuilder $scope) use ($holdsTable, $entriesTable) {
                    $scope->whereNull($holdsTable.'.stream')
                        ->orWhereColumn($holdsTable.'.stream', $entriesTable.'.stream');
                });
        });

        // The join above matches a hold on the exact stored type. A hold placed
        // under a model's class name also covers its entries stored under the
        // morph alias, and the other way round; SQL cannot map one to the
        // other, so those pairs are excluded here.
        $otherNames = [];

        foreach (LegalHold::query()->whereNull('released_at')->get(['subject_type', 'subject_id', 'stream']) as $hold) {
            foreach (MorphTypes::variants($hold->subject_type) as $type) {
                if ($type !== $hold->subject_type) {
                    $otherNames[] = [$type, $hold->subject_id, $hold->stream];
                }
            }
        }

        if ($otherNames !== []) {
            $query->whereNot(function (Builder $held) use ($otherNames) {
                foreach ($otherNames as [$type, $id, $holdStream]) {
                    $held->orWhere(fn (Builder $pair) => $pair
                        ->where('subject_type', $type)
                        ->where('subject_id', $id)
                        ->when($holdStream !== null, fn (Builder $scoped) => $scoped->where('stream', $holdStream)));
                }
            });
        }

        return $query;
    }
}
