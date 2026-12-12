<?php

declare(strict_types=1);

namespace Chronicle\Console\Commands;

use Chronicle\Reports\ReportCheck;
use Chronicle\Reports\ReportCheckType;
use Chronicle\Reports\ReportVerifier;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Verify a compliance report, for example before it is sent to an auditor.
 */
final class VerifyReportCommand extends Command
{
    /**
     * Command signature.
     */
    protected $signature = 'chronicle:verify-report
        {path : Path to the compliance report (HTML)}';

    /**
     * Command description.
     */
    protected $description = 'Verify that a compliance report is unchanged and signed by one of your keys';

    /**
     * Execute the console command.
     */
    public function handle(ReportVerifier $verifier): int
    {
        /** @var string $path */
        $path = $this->argument('path');

        $this->info('Verifying Chronicle compliance report...');
        $this->newLine();

        $result = $verifier->verify($path);
        $failed = false;

        foreach ($result->checks as $check) {
            $failed = $failed || $check->passed === false;

            $this->line(match ($check->passed) {
                true => '<info>✓</info> '.$this->passed($check),
                false => '<fg=red>✗</> '.$this->failed($check),
                null => '<comment>-</comment> '.$this->notChecked($check),
            });
        }

        $this->newLine();

        if ($result->isValid()) {
            $this->info('Report verified.');

            return self::SUCCESS;
        }

        $this->error($failed ? 'Verification failed.' : 'Not verified.');

        return self::FAILURE;
    }

    private function passed(ReportCheck $check): string
    {
        return $this->label($check->type).($check->detail === null ? '' : ' ('.$this->plain($check->detail).')');
    }

    private function failed(ReportCheck $check): string
    {
        $detail = $this->plain((string) $check->detail);

        return $this->label($check->type).': '.match ($check->type) {
            ReportCheckType::ReportHash => 'it is not the SHA-256 of the signed data',
            ReportCheckType::Page => 'the file was edited, or saved again by another program',
            default => $detail,
        };
    }

    private function notChecked(ReportCheck $check): string
    {
        return $check->type === ReportCheckType::SignedData
            ? "This report has no signed data. Reports made before Chronicle 1.17.0 don't, so the numbers\n"
                .'  on the page cannot be checked. If it was made with a later version, it was changed.'
            : $this->label($check->type).': not checked, because of the failure above';
    }

    private function label(ReportCheckType $type): string
    {
        return match ($type) {
            ReportCheckType::File => 'File',
            ReportCheckType::ReportHash => 'Report hash',
            ReportCheckType::Values => 'Values',
            ReportCheckType::Signature => 'Signature',
            ReportCheckType::Page => 'Rest of the page',
            ReportCheckType::SignedData => 'Signed data',
        };
    }

    /**
     * Text from the report, so that a changed one cannot color the output or
     * add lines to it.
     */
    private function plain(string $text): string
    {
        $text = (string) preg_replace('/\p{C}/u', '?', mb_scrub($text, 'UTF-8'));

        return OutputFormatter::escape((string) preg_replace('/\p{Z}+/u', ' ', $text));
    }
}
