<?php

declare(strict_types=1);

namespace Chronicle\Verification;

use Chronicle\Anchoring\AnchorManager;
use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\IndexedAnchorProvider;
use Chronicle\Streams\StreamName;
use Illuminate\Database\Eloquent\Collection;
use Throwable;
use WeakMap;

/**
 * Verifies that each in-scope checkpoint carries at least one valid external
 * anchor. An unanchored or invalid-anchor checkpoint fails - it is never
 * silently passed.
 *
 * A provider that keeps its own record (IndexedAnchorProvider) is checked
 * from that record by checkpoint id, never from its anchor rows, which can be
 * set to failed or deleted (GHSA-r6xh-rq3p-q94f). verify() also lists each
 * such record, and fails on an anchor whose checkpoint is gone, unless the
 * provider's missing_checkpoints config names it (GHSA-r247-2phq-4cgj).
 *
 * verify() fires AnchorVerificationPassed or AnchorVerificationFailed, unless
 * the verifier comes from withoutEvents(). The check of a single checkpoint
 * fires nothing.
 */
readonly class AnchorVerifier
{
    use FiresVerificationEvents;

    /**
     * The provider whose anchor did not verify, by checkpoint. Noted during
     * the check, as a provider asked again can answer otherwise or time out.
     *
     * @var WeakMap<Checkpoint, string>
     */
    protected WeakMap $failedProviders;

    public function __construct(
        protected AnchorManager $manager,
    ) {
        $this->failedProviders = new WeakMap;
    }

    /**
     * @param  Collection<int, Checkpoint>  $checkpoints
     */
    public function verify(Collection $checkpoints): VerificationResult
    {
        $result = $this->check($checkpoints);

        $this->fire(VerificationEvents::forAnchors($result, $checkpoints));

        return $result;
    }

    /**
     * @param  Collection<int, Checkpoint>  $checkpoints
     */
    protected function check(Collection $checkpoints): VerificationResult
    {
        $result = new VerificationResult;
        $count = 0;

        foreach ($checkpoints as $checkpoint) {
            if (! $this->checkpointHasValidAnchor($checkpoint)) {
                $result->failAnchor(new AnchorFailure(
                    checkpointId: $checkpoint->id,
                    provider: $this->failedProviders[$checkpoint] ?? null,
                    stream: $checkpoint->stream ?? StreamName::DEFAULT,
                ));

                return $result;
            }

            $count++;
        }

        if (! $this->recordsHaveTheirCheckpoints($result)) {
            return $result;
        }

        $result->success($count);

        return $result;
    }

    /**
     * Whether every anchor in the record of each IndexedAnchorProvider has a
     * checkpoint. Records the failure on the result when not.
     */
    protected function recordsHaveTheirCheckpoints(VerificationResult $result): bool
    {
        foreach ($this->indexedProviders() as $name => $provider) {
            try {
                $ids = [];

                foreach ($provider->anchoredCheckpointIds() as $id) {
                    $ids[$id] = true;
                }
            } catch (Throwable) {
                $result->failAnchor(new AnchorFailure('', $name, null), VerificationFailure::AnchorIndexUnreadable);

                return false;
            }

            $ids = array_diff(array_map(strval(...), array_keys($ids)), $this->manager->missingCheckpoints($name));

            foreach (array_chunk($ids, 500) as $chunk) {
                $present = array_filter(Checkpoint::query()->whereIn('id', $chunk)->pluck('id')->all(), is_string(...));
                $gone = array_values(array_diff($chunk, $present));

                if ($gone !== []) {
                    sort($gone);
                    $result->failAnchor(new AnchorFailure($gone[0], $name, null), VerificationFailure::AnchorWithoutCheckpoint);

                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The configured providers that keep their own record, by name.
     *
     * @return array<string, IndexedAnchorProvider>
     */
    protected function indexedProviders(): array
    {
        $indexed = [];

        foreach ($this->manager->providerNames() as $name) {
            $provider = $this->manager->provider($name);

            if ($provider instanceof IndexedAnchorProvider) {
                $indexed[$name] = $provider;
            }
        }

        return $indexed;
    }

    public function checkpointHasValidAnchor(Checkpoint $checkpoint): bool
    {
        unset($this->failedProviders[$checkpoint]);

        $indexed = $this->indexedProviders();
        $stored = false;

        // From the record, by checkpoint id: the rows of these providers are
        // not looked at. No anchor in the record means none was written.
        foreach ($indexed as $name => $provider) {
            $valid = $provider->verifyStored($checkpoint);

            if ($valid === false) {
                $this->failedProviders[$checkpoint] = $name;

                return false;
            }

            $stored = $stored || $valid === true;
        }

        $anchors = $checkpoint->anchors()
            ->where('status', 'anchored')
            ->whereNotIn('provider', array_keys($indexed))
            ->get();

        foreach ($anchors as $anchor) {
            $valid = $this->manager->provider($anchor->provider)->verify(
                $checkpoint,
                new AnchorReceipt($anchor->provider, $anchor->reference, $anchor->proof, $anchor->anchored_at ?? now()->toImmutable()),
            );

            if (! $valid) {
                $this->failedProviders[$checkpoint] = $anchor->provider;

                return false;
            }
        }

        return $stored || $anchors->isNotEmpty();
    }
}
