<?php

declare(strict_types=1);

namespace Chronicle\Events;

/**
 * Fired after a verification of checkpoint anchors passed.
 *
 * An exception thrown by a listener is reported, not thrown: it changes
 * neither the result nor the exit code of the verification.
 */
readonly class AnchorVerificationPassed
{
    /**
     * @param  int  $checked  Checkpoints whose anchors were checked
     * @param  string|null  $stream  Their stream, null when they are of several or there were none
     */
    public function __construct(
        public int $checked,
        public ?string $stream,
    ) {
        //
    }
}
