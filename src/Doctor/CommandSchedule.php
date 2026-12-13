<?php

declare(strict_types=1);

namespace Chronicle\Doctor;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;

/**
 * The commands in the schedule of the application. One that is run by system
 * cron, or from a scheduled closure or job, cannot be seen here.
 *
 * @internal
 */
final readonly class CommandSchedule
{
    public function __construct(
        protected Container $container,
    ) {
        //
    }

    public function has(string $command): bool
    {
        // As a whole word: chronicle:checkpoints:backfill is another command.
        $pattern = '/(?<![\w:-])'.preg_quote($command, '/').'(?![\w:-])/';

        foreach ($this->container->make(Schedule::class)->events() as $event) {
            if (preg_match($pattern, (string) $event->command) === 1) {
                return true;
            }
        }

        return false;
    }
}
