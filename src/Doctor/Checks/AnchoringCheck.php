<?php

declare(strict_types=1);

namespace Chronicle\Doctor\Checks;

use Chronicle\Anchoring\AnchorManager;
use Chronicle\Anchoring\CheckpointAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\DoctorCheck;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\LedgerSchema;
use Chronicle\Doctor\LedgerStreams;
use Chronicle\Streams\StreamName;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Whether the anchor providers load and their stored anchors are fine. Makes
 * no anchor to try one: some, as in a bucket with Object Lock, stay for good.
 *
 * @internal
 */
final readonly class AnchoringCheck implements DoctorCheck
{
    protected const RETRY = 'Run php artisan chronicle:anchor:retry. It prints the reason.';

    public function __construct(
        protected AnchorManager $manager,
        protected LedgerSchema $schema,
        protected LedgerStreams $streams,
    ) {
        //
    }

    public function group(): string
    {
        return 'Anchoring';
    }

    public function run(): iterable
    {
        if (! $this->manager->enabled()) {
            yield DoctorResult::skipped('Off');

            return;
        }

        $names = $this->manager->providerNames();

        if ($names === []) {
            yield DoctorResult::failure(
                'Anchoring is on, but chronicle.anchoring.providers is empty',
                'Add a provider, or set CHRONICLE_ANCHORING_ENABLED=false.',
            );
        }

        foreach ($names as $name) {
            try {
                $this->manager->provider($name);
            } catch (Throwable $e) {
                yield DoctorResult::failure(
                    "The provider $name can't be loaded: ".$e->getMessage(),
                    'Check its entry in chronicle.anchoring.providers.',
                );

                continue;
            }

            yield from $this->schema->isComplete()
                ? $this->storedAnchors($name)
                : [DoctorResult::skipped("$name is loaded. Its anchors: not checked, because of the database failure")];
        }
    }

    /**
     * @return list<DoctorResult>
     */
    protected function storedAnchors(string $name): array
    {
        $latest = $this->anchors($name)->orderByDesc('created_at')->orderByDesc('id')->first();
        $results = [];

        if ($latest?->status === 'failed') {
            $results[] = DoctorResult::failure("The latest anchor of $name failed", self::RETRY);
        } elseif (($failed = $this->anchors($name)->where('status', 'failed')->count()) > 0) {
            $results[] = DoctorResult::warning("$failed older ".($failed === 1 ? 'anchor' : 'anchors')." of $name failed", self::RETRY);
        }

        $pending = $this->anchors($name)->where('status', 'pending')->where('created_at', '<', now()->subHour())->count();

        if ($pending > 0) {
            $results[] = DoctorResult::warning(
                ($pending === 1 ? "1 anchor of $name has" : "$pending anchors of $name have").' been pending for over an hour',
                'Run php artisan chronicle:anchor:retry --status=pending.',
            );
        }

        $missing = $this->streamsWithoutAnchor($name);

        if ($missing !== []) {
            $results[] = $this->missingAnchors($name, $missing);
        }

        return $results === [] ? [DoctorResult::ok("$name is loaded, ".match ($latest?->status) {
            null => 'nothing is anchored yet',
            'anchored' => 'and its latest anchor is stored',
            default => "and its latest anchor is $latest->status",
        })] : $results;
    }

    /**
     * The streams whose newest checkpoint should have been anchored by now,
     * when neither it nor a later one was. An anchor is stored once its job
     * starts, so without a queue worker there is not even a pending one.
     *
     * @return list<string>
     */
    protected function streamsWithoutAnchor(string $name): array
    {
        return array_values(array_filter($this->streams->withEntries(), function (string $stream) use ($name): bool {
            $due = Checkpoint::query()
                ->where('stream', $stream)
                ->where('created_at', '<', now()->subHour())
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            return $due !== null && ! $this->anchors($name)
                ->whereHas('checkpoint', fn (Builder $query) => $query
                    ->where('stream', $stream)
                    ->where('created_at', '>=', $due->created_at))
                ->exists();
        }));
    }

    /**
     * @param  non-empty-list<string>  $streams
     */
    protected function missingAnchors(string $name, array $streams): DoctorResult
    {
        $fix = 'Check that a queue worker runs for the anchoring queue, then run php artisan chronicle:checkpoint --anchor';
        $count = count($streams);

        if ($count === 1) {
            return DoctorResult::warning(
                "The newest checkpoint over an hour old of the $streams[0] stream has no $name anchor",
                $fix.(StreamName::isDefault($streams[0]) ? '' : " --stream=$streams[0]").'.',
            );
        }

        $more = $count - LedgerStreams::NAMED;

        return DoctorResult::warning(
            "The newest checkpoints over an hour old of $count streams have no $name anchor: "
                .implode(', ', array_slice($streams, 0, LedgerStreams::NAMED)).($more > 0 ? " and $more more" : ''),
            "$fix --all-streams.",
        );
    }

    /**
     * @return Builder<CheckpointAnchor>
     */
    protected function anchors(string $name): Builder
    {
        return CheckpointAnchor::query()->where('provider', $name);
    }
}
