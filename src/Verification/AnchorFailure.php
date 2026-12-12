<?php

declare(strict_types=1);

namespace Chronicle\Verification;

/**
 * A checkpoint whose external anchor is missing or does not verify.
 */
readonly class AnchorFailure
{
    /**
     * @param  string|null  $provider  The provider of the anchor that does not verify, null when the checkpoint has none to blame
     * @param  string|null  $stream  Null when the checkpoint of the anchor no longer exists
     */
    public function __construct(
        public string $checkpointId,
        public ?string $provider,
        public ?string $stream,
    ) {
        //
    }
}
