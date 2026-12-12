<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Illuminate\Foundation\Exceptions\Handler;
use Throwable;
use UnexpectedValueException;

/**
 * Laravel's exception handler with a log it cannot write to.
 */
class UnwritableLogHandler extends Handler
{
    public function report(Throwable $e): void
    {
        throw new UnexpectedValueException('The stream or file "laravel.log" could not be opened in append mode');
    }
}
