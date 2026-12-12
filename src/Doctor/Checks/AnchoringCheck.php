<?php

declare(strict_types=1);

namespace Chronicle\Doctor\Checks;

use Chronicle\Anchoring\AnchorManager;
use Chronicle\Anchoring\CheckpointAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\DoctorCheck;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\LedgerSchema;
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

        if ($latest === null) {
            return [DoctorResult::ok("$name is loaded, nothing is anchored yet")];
        }

        $results = [];

        if ($latest->status === 'failed') {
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

        $missing = $this->checkpointWithoutAnchor($name);

        if ($missing !== null) {
            $results[] = DoctorResult::warning(
                "The newest checkpoint over an hour old has no $name anchor",
                'Check that a queue worker runs for the anchoring queue, then run php artisan chronicle:checkpoint --anchor'
                    .(StreamName::isDefault($missing->stream) ? '' : " --stream=$missing->stream").'.',
            );
        }

        return $results === []
            ? [DoctorResult::ok("$name is loaded, and its latest anchor is ".($latest->status === 'anchored' ? 'stored' : $latest->status))]
            : $results;
    }

    /**
     * The newest checkpoint that should have been anchored by now, when
     * neither it nor a later one was. An anchor is stored once its job starts,
     * so without a queue worker there is not even a pending one.
     *
     * Null when the provider anchored nothing before it: anchoring can have
     * been turned on later.
     */
    protected function checkpointWithoutAnchor(string $name): ?Checkpoint
    {
        $due = Checkpoint::query()
            ->where('created_at', '<', now()->subHour())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($due === null) {
            return null;
        }

        $anchored = fn (string $operator): bool => $this->anchors($name)
            ->whereHas('checkpoint', fn (Builder $query) => $query->where('created_at', $operator, $due->created_at))
            ->exists();

        return ! $anchored('>=') && $anchored('<') ? $due : null;
    }

    /**
     * @return Builder<CheckpointAnchor>
     */
    protected function anchors(string $name): Builder
    {
        return CheckpointAnchor::query()->where('provider', $name);
    }
}
