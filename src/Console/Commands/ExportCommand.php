<?php

declare(strict_types=1);

namespace Chronicle\Console\Commands;

use Chronicle\Console\Concerns\ChecksStream;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Exports\ExportManager;
use Chronicle\Streams\StreamName;
use Illuminate\Console\Command;
use Throwable;

/**
 * Export Chronicle entries to a verifiable dataset.
 */
final class ExportCommand extends Command
{
    use ChecksStream;

    /**
     * The command signature.
     */
    protected $signature = 'chronicle:export
        {path : Directory where the export will be written}
        {--stream= : Export this stream instead of the default one}';

    /**
     * The command description.
     */
    protected $description = 'Export Chronicle entries as a verifiable dataset';

    /**
     * Execute the console command.
     */
    public function handle(ExportManager $exports): int
    {
        /** @var string $path */
        $path = $this->argument('path');

        /** @var string|null $streamOption */
        $streamOption = $this->option('stream');

        try {
            $stream = StreamName::normalize($streamOption);
        } catch (InvalidStreamException $e) {
            $this->error('Export failed.');
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $missing = $this->whyStreamIsMissing($stream);

        if ($missing !== null) {
            $this->error("Nothing was exported: $missing".(StreamName::isDefault($stream) ? ' Use --stream=<name>.' : ''));

            return self::FAILURE;
        }

        $this->info(StreamName::isDefault($stream)
            ? 'Exporting Chronicle dataset...'
            : "Exporting Chronicle dataset for stream [$stream]...");
        $this->newLine();

        try {
            $result = $exports->export($path, $stream);
        } catch (Throwable $e) {
            $this->error('Export failed.');
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Export completed successfully.');
        $this->newLine();

        if (! StreamName::isDefault($stream)) {
            $this->line("Stream: <info>$stream</info>");
        }

        $this->line("Entries exported: <info>$result->entryCount</info>");
        $this->line("Dataset hash: <comment>$result->datasetHash</comment>");
        $this->line('Chain head: <comment>'.($result->chainHead ?? '(empty ledger)').'</comment>');

        return self::SUCCESS;
    }
}
