<?php

declare(strict_types=1);

namespace Chronicle\Exceptions;

use Throwable;

/**
 * Reported, never thrown, when an authentication event could not be recorded.
 * The cause is the previous exception.
 *
 * Laravel leaves some exceptions out of the log, such as a model that was not
 * found. A missing audit entry must not go unnoticed for that, so the cause is
 * reported inside this one, which also names the event that is missing.
 */
final class AuthEventNotRecordedException extends ChronicleException
{
    public static function for(string $action, Throwable $cause): self
    {
        return new self("Chronicle could not record the auth event [$action].", 0, $cause);
    }
}
