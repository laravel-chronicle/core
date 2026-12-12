<?php

declare(strict_types=1);

namespace Chronicle\Verification;

/**
 * Lets a verifier fire its events, and hand out a copy that does not.
 */
trait FiresVerificationEvents
{
    /**
     * A copy of this verifier that fires no events. The verifier it is called
     * on is unchanged.
     */
    public function withoutEvents(): static
    {
        $copy = clone $this;
        VerificationEvents::silence($copy);

        return $copy;
    }

    /**
     * A copy that fires no events either when this verifier does not.
     */
    protected function copy(): static
    {
        return VerificationEvents::isSilent($this) ? $this->withoutEvents() : clone $this;
    }

    protected function fire(object $event): void
    {
        if (! VerificationEvents::isSilent($this)) {
            VerificationEvents::fire($event);
        }
    }
}
