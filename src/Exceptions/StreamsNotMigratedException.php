<?php

declare(strict_types=1);

namespace Chronicle\Exceptions;

use Throwable;

/**
 * Thrown when an entry is recorded in a named stream before the streams
 * migrations ran. Entries of the default stream are still written then, as the
 * single chain the ledger had before streams.
 */
final class StreamsNotMigratedException extends ChronicleException
{
    /**
     * @param  list<string>  $migrations  The migrations still to run.
     */
    public static function forStream(string $stream, array $migrations, ?Throwable $previous = null): self
    {
        return new self(sprintf(
            'Chronicle cannot record in stream [%s]: the %s %s not run yet. Run "php artisan migrate" (after "php artisan vendor:publish --tag=chronicle-migrations" if you publish the migrations). Until then only the default stream can be written.',
            $stream,
            implode(' and ', array_map(static fn (string $migration): string => "[{$migration}]", $migrations)),
            count($migrations) === 1 ? 'migration has' : 'migrations have',
        ), 0, $previous);
    }
}
