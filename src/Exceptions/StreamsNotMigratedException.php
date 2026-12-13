<?php

declare(strict_types=1);

namespace Chronicle\Exceptions;

use Throwable;

/**
 * Thrown when an entry is recorded in a named stream before the streams
 * migrations ran. Entries of the default stream are still written then, as the
 * single chain the ledger had before streams.
 *
 * Also thrown when the ledger is verified, exported or reported on before the
 * `stream` column is there: every read filters on it.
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
            self::listed($migrations),
            count($migrations) === 1 ? 'migration has' : 'migrations have',
        ), 0, $previous);
    }

    /**
     * @param  list<string>  $migrations  The migrations still to run.
     */
    public static function forReading(array $migrations): self
    {
        return new self(sprintf(
            'Chronicle cannot read the ledger: the %s %s not run yet. Run "php artisan migrate" (after "php artisan vendor:publish --tag=chronicle-migrations" if you publish the migrations). Until then the ledger cannot be verified, exported or reported on.',
            self::listed($migrations),
            count($migrations) === 1 ? 'migration has' : 'migrations have',
        ));
    }

    /**
     * @param  list<string>  $migrations
     */
    private static function listed(array $migrations): string
    {
        return implode(' and ', array_map(static fn (string $migration): string => "[{$migration}]", $migrations));
    }
}
