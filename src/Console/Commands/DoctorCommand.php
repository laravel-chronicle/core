<?php

declare(strict_types=1);

namespace Chronicle\Console\Commands;

use Chronicle\Doctor\Doctor;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\DoctorStatus;
use Chronicle\Support\ConsoleText;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Check the setup of Chronicle, for example after an install or in a deploy script.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'chronicle:doctor
        {--strict : Exit with an error on warnings too}
        {--max-age=7 : Days an entry may wait for a checkpoint, and a ledger for a verification, before it is a warning}';

    protected $description = 'Check the setup of Chronicle and say how to fix what is wrong';

    public function handle(Doctor $doctor): int
    {
        $maxAge = filter_var($this->option('max-age'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 36500]]);

        if (! is_int($maxAge)) {
            $this->error('--max-age must be a whole number of days, from 1 to 36500.');

            return self::FAILURE;
        }

        $failures = 0;
        $warnings = 0;

        foreach ($doctor->run($maxAge) as $group => $results) {
            $this->line($this->plain($group));

            foreach ($results as $result) {
                $this->printResult($result);

                $failures += (int) ($result->status === DoctorStatus::Failure);
                $warnings += (int) ($result->status === DoctorStatus::Warning);
            }
        }

        $this->newLine();

        if ($failures === 0 && $warnings === 0) {
            $this->info('Everything is fine.');

            return self::SUCCESS;
        }

        $found = array_filter([
            $failures === 0 ? null : $failures.' '.Str::plural('failure', $failures),
            $warnings === 0 ? null : $warnings.' '.Str::plural('warning', $warnings),
        ]);

        $this->line(implode(', ', $found).'.');

        return $failures > 0 || $this->option('strict') ? self::FAILURE : self::SUCCESS;
    }

    private function printResult(DoctorResult $result): void
    {
        $mark = match ($result->status) {
            DoctorStatus::Ok => '<info>✓</info>',
            DoctorStatus::Warning => '<comment>!</comment>',
            DoctorStatus::Failure => '<fg=red>✗</>',
            DoctorStatus::Skipped => '<comment>-</comment>',
        };

        $this->line("  $mark ".$this->plain($result->message));

        if ($result->fix !== null) {
            $this->line('    '.$this->plain($result->fix));
        }
    }

    /**
     * Messages can hold the text of an exception, which often has several lines.
     */
    private function plain(string $text): string
    {
        return ConsoleText::plain((string) preg_replace('/\s+/', ' ', $text));
    }
}
