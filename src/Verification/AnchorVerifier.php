<?php

declare(strict_types=1);

namespace Chronicle\Verification;

use Chronicle\Anchoring\AnchorManager;
use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Streams\StreamName;
use Illuminate\Database\Eloquent\Collection;
use WeakMap;

/**
 * Verifies that each in-scope checkpoint carries at least one valid external
 * anchor. An unanchored or invalid-anchor checkpoint fails - it is never
 * silently passed.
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

        $result->success($count);

        return $result;
    }

    public function checkpointHasValidAnchor(Checkpoint $checkpoint): bool
    {
        unset($this->failedProviders[$checkpoint]);

        $anchors = $checkpoint->anchors()->where('status', 'anchored')->get();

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

        return $anchors->isNotEmpty();
    }
}
