<?php

declare(strict_types=1);

namespace Chronicle\Doctor\Checks;

use Carbon\CarbonInterface;
use Chronicle\Contracts\DoctorCheck;
use Chronicle\Doctor\CommandSchedule;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\LedgerSchema;
use Chronicle\Doctor\LedgerStreams;
use Chronicle\Facades\Chronicle;
use Chronicle\Streams\StreamName;
use Chronicle\Verification\PrunedStream;
use Chronicle\Verification\VerificationRun;
use Illuminate\Support\Str;

/**
 * Whether the ledger is verified, from what its runs recorded. The schedule
 * only counts while there are none to tell from.
 *
 * @internal
 */
final readonly class VerificationCheck implements DoctorCheck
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
        return 'Verification';
    }

    public function run(): iterable
    {
        if (! $this->schema->isComplete()) {
            return [DoctorResult::skipped('Not checked, because of the database failure')];
        }

        $limit = now()->subDays($this->maxAgeDays);
        $verified = false;
        $failed = [];
        $late = [];

        $streams = $this->streams->withEntries();

        if ($streams === [] && VerificationRun::query()->exists()) {
            return [DoctorResult::ok('No entries are left to verify')];
        }

        foreach ($streams as $stream) {
            // A failure holds until the whole stream passes, as for --resume:
            // a later run of another mode may not have read what is broken.
            $deciding = VerificationRun::query()->forStream($stream)->decidingResume()->latestFirst()->first();
            $last = VerificationRun::latestFor($stream);
            $verified = $verified || $last !== null;

            if ($deciding !== null && ! $deciding->isPassed()) {
                $failed[] = $this->failed($stream, $deciding);
            } elseif ($last === null) {
                if ($this->oldestEntry($stream)?->lt($limit)) {
                    $late[] = DoctorResult::warning("The $stream stream was never verified", $this->scheduleIt($stream));
                }
            } elseif ($this->finishedAt($last)->lt($limit)) {
                $days = (int) $this->finishedAt($last)->diffInDays(now());

                $late[] = DoctorResult::warning(
                    "The last verification of the $stream stream was $days ".Str::plural('day', $days).' ago',
                    $this->scheduleIt($stream),
                );
            }
        }

        if ($failed !== [] || $late !== []) {
            return $this->named([...$failed, ...$late]);
        }

        if ($verified) {
            return [DoctorResult::ok("The last verifications passed, and nothing has waited longer than $this->maxAgeDays ".Str::plural('day', $this->maxAgeDays).' for one')];
        }

        return [$this->schedule->has('chronicle:verify')
            ? DoctorResult::ok('Nothing was verified yet, and chronicle:verify is in the schedule')
            : DoctorResult::warning(
                'Nothing was verified yet, and chronicle:verify is not in the schedule',
                'Schedule it, for example daily, unless you run it in another way.',
            )];
    }

    protected function failed(string $stream, VerificationRun $run): DoctorResult
    {
        return DoctorResult::warning(
            "The $stream stream failed verification on ".$this->finishedAt($run)->toDateString()
                .($run->failure_code === null ? '' : ": $run->failure_code"),
            // Not a plain run: that one cannot pass on a pruned ledger.
            'Run php artisan chronicle:verify --resume'.(StreamName::isDefault($stream) ? '' : " --stream=$stream").' and look into what it reports.',
        );
    }

    protected function scheduleIt(string $stream): string
    {
        return 'Schedule chronicle:verify'
            .(StreamName::isDefault($stream) ? '' : ' --all-streams')
            // Every plain run would fail on a pruned stream.
            .((new PrunedStream($stream))->completeFrom() === null ? '' : ' --resume')
            .', or check that the scheduler runs.';
    }

    /**
     * When the run ended. Runs from before 1.18 only have created_at.
     */
    protected function finishedAt(VerificationRun $run): CarbonInterface
    {
        return $run->finished_at ?? $run->created_at;
    }

    protected function oldestEntry(string $stream): ?CarbonInterface
    {
        return Chronicle::newEntryQuery()->where('stream', $stream)->orderBy('sequence')->first(['id', 'created_at'])?->created_at;
    }

    /**
     * @param  list<DoctorResult>  $results
     * @return list<DoctorResult>
     */
    protected function named(array $results): array
    {
        $more = count($results) - LedgerStreams::NAMED;

        if ($more <= 0) {
            return $results;
        }

        return [
            ...array_slice($results, 0, LedgerStreams::NAMED),
            DoctorResult::warning(
                "$more more ".($more === 1 ? 'stream has' : 'streams have').' a failed, old or missing verification',
                'Run php artisan chronicle:verify --all-streams --resume.',
            ),
        ];
    }
}
