<?php

declare(strict_types=1);

namespace Chronicle\Console\Commands;

use Carbon\Carbon;
use Chronicle\Console\Concerns\ChecksStream;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Reports\ComplianceReport;
use Chronicle\Streams\StreamName;
use Illuminate\Console\Command;
use Throwable;

/**
 * Artisan command that generates a signed compliance report for the ledger.
 */
final class ReportCommand extends Command
{
    use ChecksStream;

    protected $signature = 'chronicle:report
        {path : File path where the HTML report will be written}
        {--from= : Start of reporting period (Y-m-d or ISO 8601)}
        {--to= : End of reporting period (Y-m-d or ISO 8601)}
        {--stream= : Report on this stream instead of the default one}';

    protected $description = 'Generate a signed compliance report for the Chronicle ledger';

    public function handle(ComplianceReport $reports): int
    {
        /** @var string $path */
        $path = $this->argument('path');

        /** @var string|null $fromOption */
        $fromOption = $this->option('from');

        /** @var string|null $toOption */
        $toOption = $this->option('to');

        /** @var string|null $streamOption */
        $streamOption = $this->option('stream');

        try {
            $stream = StreamName::normalize($streamOption);
        } catch (InvalidStreamException $e) {
            $this->error('Report generation failed.');
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $missing = $this->whyStreamIsMissing($stream);

        if ($missing !== null) {
            $this->error("Nothing was reported: $missing".(StreamName::isDefault($stream) ? ' Use --stream=<name>.' : ''));

            return self::FAILURE;
        }

        $from = $fromOption !== null ? Carbon::parse($fromOption) : null;
        $to = $toOption !== null ? Carbon::parse($toOption) : null;

        $this->info('Generating Chronicle compliance report...');
        $this->newLine();

        try {
            $result = $reports->generate($path, $from, $to, $stream);
        } catch (Throwable $e) {
            $this->error('Report generation failed.');
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Report generated successfully.');
        $this->newLine();

        if (! StreamName::isDefault($stream)) {
            $this->line("Stream: <info>$stream</info>");
        }

        $this->line("Entries: <info>$result->entryCount</info>");
        $this->line('Chain head: <comment>'.($result->chainHead ?? '(empty ledger)').'</comment>');
        $this->line("Report hash: <comment>$result->reportHash</comment>");
        $this->line("Written to: <comment>$path</comment>");

        return self::SUCCESS;
    }
}
