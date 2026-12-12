<?php

declare(strict_types=1);

namespace Chronicle\Verification;

use Chronicle\Anchoring\AnchorManager;
use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Anchoring\CheckpointAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Streams\StreamName;
use Illuminate\Database\Eloquent\Collection;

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

    public function __construct(
        protected AnchorManager $manager,
    ) {
        //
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
                    provider: $this->failedProvider($checkpoint),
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
        $anchors = $this->anchorsOf($checkpoint);

        return $anchors->isNotEmpty() && $anchors->every(fn (CheckpointAnchor $anchor): bool => $this->anchorIsValid($checkpoint, $anchor));
    }

    /**
     * The provider of the first anchor that does not verify, null when the
     * checkpoint has no anchor to blame.
     */
    protected function failedProvider(Checkpoint $checkpoint): ?string
    {
        return $this->anchorsOf($checkpoint)
            ->first(fn (CheckpointAnchor $anchor): bool => ! $this->anchorIsValid($checkpoint, $anchor))
            ?->provider;
    }

    /**
     * @return Collection<int, CheckpointAnchor>
     */
    protected function anchorsOf(Checkpoint $checkpoint): Collection
    {
        return $checkpoint->anchors()->where('status', 'anchored')->get();
    }

    protected function anchorIsValid(Checkpoint $checkpoint, CheckpointAnchor $anchor): bool
    {
        return $this->manager->provider($anchor->provider)->verify(
            $checkpoint,
            new AnchorReceipt($anchor->provider, $anchor->reference, $anchor->proof, $anchor->anchored_at ?? now()->toImmutable()),
        );
    }
}
