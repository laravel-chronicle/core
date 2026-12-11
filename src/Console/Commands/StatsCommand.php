<?php

declare(strict_types=1);

namespace Chronicle\Console\Commands;

use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Query\LedgerStats;
use Chronicle\Streams\StreamName;
use Illuminate\Console\Command;
use JsonException;

/**
 * Artisan command that displays Chronicle ledger statistics.
 */
final class StatsCommand extends Command
{
    protected $signature = 'chronicle:stats
        {--json : Output stats as JSON instead of formatted text}
        {--stream= : Show the stats of this stream only (default: every stream together)}
        {--by-stream : Add the entry count of each stream}';

    protected $description = 'Display Chronicle ledger statistics';

    /**
     * @throws JsonException
     */
    public function handle(): int
    {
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

        $stats = LedgerStats::compute(stream: $stream);
        $byStream = $this->option('by-stream') ? LedgerStats::countsByStream() : null;

        if ($this->option('json')) {
            return $this->outputJson($stats, $byStream);
        }

        return $this->outputFormatted($stats, $byStream);
    }

    /**
     * @param  array<string, int>|null  $byStream
     */
    protected function outputFormatted(LedgerStats $stats, ?array $byStream = null): int
    {
        if ($stats->isEmpty()) {
            $this->line('Chronicle ledger is empty. No entries have been recorded yet.');

            return self::SUCCESS;
        }

        $this->line('Chronicle Ledger Stats');
        $this->line('======================');
        $this->newLine();

        $this->line('  Total entries:    '.number_format($stats->totalEntries()));
        $this->line('  Oldest entry:     '.($stats->oldestEntryAt()?->format('Y-m-d H:i:s T') ?? '-'));
        $this->line('  Newest entry:     '.($stats->newestEntryAt()?->format('Y-m-d H:i:s T') ?? '-'));
        $this->line('  Checkpoints:      '.number_format($stats->checkpointCount()));
        $this->newLine();

        $this->line('  Top Actions');
        $this->line('  -----------');
        $this->table(
            ['Action', 'Count'],
            array_map(
                fn (array $row): array => [$row['action'], number_format($row['count'])],
                $stats->topActions(),
            ),
        );
        $this->newLine();

        if ($byStream !== null) {
            $this->line('  Streams');
            $this->line('  -------');
            $this->table(
                ['Stream', 'Entries'],
                array_map(
                    fn (string $name, int $count): array => [$name, number_format($count)],
                    array_keys($byStream),
                    array_values($byStream),
                ),
            );
            $this->newLine();
        }

        $this->line('  Activity (last 30 days)');
        $this->line('  -----------------------');
        foreach ($stats->dailyActivity() as $day) {
            $this->line(sprintf('  %-14s %s', $day['date'], number_format($day['count'])));
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>|null  $byStream
     *
     * @throws JsonException
     */
    protected function outputJson(LedgerStats $stats, ?array $byStream = null): int
    {
        $data = [
            'total_entries' => $stats->totalEntries(),
            'oldest_entry_at' => $stats->oldestEntryAt()?->toIso8601String(),
            'newest_entry_at' => $stats->newestEntryAt()?->toIso8601String(),
            'checkpoint_count' => $stats->checkpointCount(),
            'top_actions' => $stats->topActions(),
            'daily_activity' => $stats->dailyActivity(),
        ];

        if ($byStream !== null) {
            $data['streams'] = (object) $byStream;
        }

        $this->line(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
