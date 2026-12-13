<?php

declare(strict_types=1);

namespace Chronicle\Streams;

use Chronicle\Entry\PendingEntry;
use Chronicle\Exceptions\StreamsNotMigratedException;
use Chronicle\Facades\Chronicle;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * Which of the streams migrations the ledger's schema has, and how a write
 * goes on when the code was deployed before they ran.
 *
 * Nothing is inspected on a write that succeeds. A write that fails with a
 * database error looks at the schema once: when a streams migration is still
 * to run, an entry of the default stream is written again the way the schema
 * as it is expects - the single chain every ledger had before streams - and an
 * entry of any other stream is refused with the migrations to run. The state
 * is never remembered: the next write tries the migrated schema first again.
 *
 * @internal
 */
final class StreamSchema
{
    /**
     * Adds the `stream` column and the (stream, sequence) index.
     */
    public const STREAM_COLUMN_MIGRATION = 'add_stream_to_chronicle_tables';

    /**
     * Creates the stream registry.
     */
    public const REGISTRY_MIGRATION = 'create_chronicle_streams_table';

    /**
     * A migration that lands while a write is on its way costs two passes:
     * the one that fails on the schema as it was, and the one that sees the
     * migration land behind the head lock. With both landing during one
     * write, the write that succeeds is the fifth.
     */
    private const PASSES = 5;

    public function __construct(
        public readonly bool $streamColumn,
        public readonly bool $registry,
    ) {
        //
    }

    /**
     * Read the schema the connection sees.
     */
    public static function inspect(ConnectionInterface $db): self
    {
        if (! $db instanceof Connection) {
            return new self(true, true);
        }

        $schema = $db->getSchemaBuilder();

        return new self(
            $schema->hasColumn(Config::string('chronicle.tables.entries', 'chronicle_entries'), 'stream'),
            $schema->hasTable(Config::string('chronicle.tables.streams', 'chronicle_streams')),
        );
    }

    /**
     * Stop a read of the ledger when the `stream` column is not there yet.
     *
     * Every read filters on that column. On SQLite a filter on a column that
     * is missing compares the quoted name as text and finds nothing, so a
     * verifier would pass without reading an entry; other drivers stop with a
     * database error. The registry is not read here: without it the ledger
     * reads as it did before streams.
     *
     * @throws StreamsNotMigratedException
     */
    public static function assertReadable(): void
    {
        $schema = self::inspect(Chronicle::newEntryQuery()->getConnection());

        if (! $schema->streamColumn) {
            throw StreamsNotMigratedException::forReading($schema->pendingMigrations());
        }
    }

    public function isCurrent(): bool
    {
        return $this->streamColumn && $this->registry;
    }

    public function equals(self $other): bool
    {
        return $this->streamColumn === $other->streamColumn && $this->registry === $other->registry;
    }

    /**
     * The migrations still to run, in the order they run.
     *
     * @return list<string>
     */
    public function pendingMigrations(): array
    {
        return array_values(array_filter([
            $this->streamColumn ? null : self::STREAM_COLUMN_MIGRATION,
            $this->registry ? null : self::REGISTRY_MIGRATION,
        ]));
    }

    /**
     * Run a write of the entry's chain and persist stages, and run it again
     * against the schema as it is when a streams migration is still to run.
     *
     * $write must open its own transaction or savepoint, so that a failed
     * pass leaves nothing behind and, on PostgreSQL, leaves the connection
     * usable for the next one.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $write
     * @return TReturn
     *
     * @throws StreamsNotMigratedException
     * @throws Throwable
     */
    public static function writing(ConnectionInterface $db, PendingEntry $entry, Closure $write): mixed
    {
        for ($pass = 1; ; $pass++) {
            try {
                return $write();
            } catch (StreamSchemaChanged $e) {
                // A migration ran while this write was on its way: start over
                // on the migrated schema.
                if ($pass >= self::PASSES) {
                    throw $e;
                }

                $entry->onStreamSchema(null);
            } catch (UniqueConstraintViolationException $e) {
                throw $e;
            } catch (QueryException $e) {
                if ($pass >= self::PASSES || $entry->streamSchema() !== null) {
                    throw $e;
                }

                try {
                    $schema = self::inspect($db);
                } catch (Throwable) {
                    throw $e;
                }

                if ($schema->isCurrent()) {
                    throw $e;
                }

                if (! StreamName::isDefault($entry->stream())) {
                    throw StreamsNotMigratedException::forStream($entry->stream(), $schema->pendingMigrations(), $e);
                }

                $entry->onStreamSchema($schema);
            }
        }
    }
}
