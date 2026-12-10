<?php

declare(strict_types=1);

namespace Chronicle\Pipeline;

use Chronicle\Contracts\EntryProcessor;
use Chronicle\Entry\Entry;
use Chronicle\Entry\PendingEntry;
use Chronicle\Facades\Chronicle;
use Chronicle\Hashing\ChainHasher;
use Chronicle\Streams\StreamName;
use Chronicle\Streams\StreamSchema;
use Chronicle\Streams\StreamSchemaChanged;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Pipeline processor that attaches the entry chain hash.
 *
 * Appends to the entry's own stream: the head it reads, the lock it takes and
 * the genesis it seeds from belong to that stream alone, so writers of
 * different streams never wait on each other.
 *
 * Uses row-level locking to prevent concurrent chain forks. On PostgreSQL the
 * row lock alone does not serialise writers: a transaction that waited for the
 * lock on the head re-reads that same row once it is released, not the entry
 * committed in the meantime, and so takes the same sequence. On an empty ledger
 * there is no row to lock at all. A transaction-level advisory lock is taken
 * first there, so the head is read only after the previous writer committed. It
 * is held until the transaction ends. The lock is keyed on the entries table
 * PostgreSQL resolves and its schema: the default stream's on that alone, as it
 * was before streams; any other stream's on the table and the stream, in a key
 * space of its own.
 *
 * Both locks assume READ COMMITTED, the default on PostgreSQL, where every
 * statement reads the latest committed data. Under REPEATABLE READ or
 * SERIALIZABLE the snapshot is taken at the transaction's first statement, so
 * a writer that waited for the lock still reads the head as it was then, and
 * loses its place however often it is tried. A caller that wraps Chronicle
 * writes in a transaction at one of those levels must handle the unique
 * violation itself.
 *
 * This processor expects to run inside an open DB transaction.
 */
final class ChainHashEntry implements EntryProcessor
{
    /**
     * The lock key for the entries table PostgreSQL resolves for the bound name:
     * `schema.table`, or the bare table name in `public`.
     */
    private const LOCK_KEY = "(select case when n.nspname = 'public' then c.relname else n.nspname || '.' || c.relname end from pg_class c join pg_namespace n on n.oid = c.relnamespace where c.oid = ?::regclass)";

    private const REMEMBERED_STREAMS = 10_000;

    /**
     * Streams whose registry row this process has seen committed.
     *
     * @var array<string, true>
     */
    private static array $registered = [];

    protected ChainHasher $hasher;

    public function __construct(ChainHasher $hasher)
    {
        $this->hasher = $hasher;
    }

    public function process(PendingEntry $entry): PendingEntry
    {
        /** @var string|null $configured */
        $configured = Config::get('chronicle.connection');

        $db = is_string($configured) && $configured !== ''
            ? DB::connection($configured)
            : DB::connection();

        if ($db->transactionLevel() === 0) {
            throw new LogicException('ChainHashEntry must run inside an open DB transaction.');
        }

        $stream = $entry->stream();
        $schema = $entry->streamSchema();

        if ($schema !== null) {
            $head = $this->headBeforeMigrations($db, $stream, $schema);
        } elseif ($db->getDriverName() === 'pgsql') {
            ['sql' => $sql, 'bindings' => $bindings] = self::advisoryLock($db, $stream);

            $db->select($sql, $bindings);

            $head = $this->lockedHead($stream);

            if ($head === null) {
                self::registerStream($db, $stream);
            }
        } else {
            $head = $this->headBehindRegistryRow($db, $stream);
        }

        $previous = $head->chain_hash ?? ChainHasher::genesis($stream);
        $sequence = ($head->sequence ?? 0) + 1;

        /** @var string $payloadHash */
        $payloadHash = $entry->payloadHash();

        $chainHash = $this->hasher->hash(
            $previous,
            $payloadHash,
        );

        $entry->setChainHash($chainHash);
        $entry->setSequence($sequence);

        return $entry;
    }

    /**
     * Lock and read the head of the default stream on a ledger whose streams
     * migrations are still to run, the way the code before them did: the
     * advisory lock on PostgreSQL, then the head row, and no registry row.
     * Without a `stream` column every entry is one of the default stream.
     *
     * The head read locks the entries table against a change of its columns
     * until the transaction ends, so the schema is looked at once more after
     * it: when a migration ran in the meantime the write starts over, and when
     * none did, none can add the column before this entry is committed.
     *
     * @throws StreamSchemaChanged
     */
    protected function headBeforeMigrations(Connection $db, string $stream, StreamSchema $schema): ?Entry
    {
        if (! StreamName::isDefault($stream)) {
            throw new LogicException('Only the default stream can be written before the streams migrations ran.');
        }

        if ($db->getDriverName() === 'pgsql') {
            ['sql' => $sql, 'bindings' => $bindings] = self::advisoryLock($db, $stream);

            $db->select($sql, $bindings);
        }

        $head = $this->lockedHead($schema->streamColumn ? $stream : null);

        if (! StreamSchema::inspect($db)->equals($schema)) {
            throw new StreamSchemaChanged;
        }

        return $head;
    }

    /**
     * The stream's head, read with a row lock. Without a stream, the head of
     * a ledger that has no `stream` column yet.
     */
    protected function lockedHead(?string $stream): ?Entry
    {
        /** @var Entry|null $head */
        $head = Chronicle::newEntryQuery()
            ->when($stream !== null, fn ($query) => $query->where('stream', $stream))
            ->orderByDesc('sequence')
            ->lockForUpdate()
            ->first(['sequence', 'chain_hash']);

        return $head;
    }

    /**
     * Lock the stream on MySQL, MariaDB and SQLite, and read its head.
     *
     * A stream this process has registered is read in one statement that
     * joins its registry row to its entries, so the row lock comes first and
     * the head follows, at the cost of the single locking read of old. Writers
     * of one stream queue on the registry row, in the same order every time,
     * instead of meeting in the index of the entries.
     *
     * Any other stream, and a known one that reads no head, upserts its
     * registry row first: that takes the row lock, and adds the row when the
     * stream is new. A new stream then has a row to lock rather than an index
     * gap, so writers of adjacent new streams never wait on each other, and
     * the writer that added the row and sees no entry has no head to lock.
     */
    protected function headBehindRegistryRow(Connection $db, string $stream): ?Entry
    {
        $key = self::registryKey($db, $stream);

        if (isset(self::$registered[$key])) {
            $head = $this->lockedHeadWithRegistryRow($db, $stream);

            if ($head !== null) {
                return $head;
            }

            unset(self::$registered[$key]);
        }

        $added = self::lockStream($db, $stream);

        $db->afterCommit(static function () use ($key): void {
            self::remember($key);
        });

        return $added && ! Chronicle::newEntryQuery()->where('stream', $stream)->exists()
            ? null
            : $this->lockedHead($stream);
    }

    protected function lockedHeadWithRegistryRow(Connection $db, string $stream): ?Entry
    {
        $query = Chronicle::newEntryQuery();
        $entries = $query->getModel()->getTable();
        $streams = self::streamsTable();

        /** @var Entry|null $head */
        $head = $query
            ->join($streams, "{$streams}.stream", '=', "{$entries}.stream")
            ->where("{$streams}.stream", $stream)
            ->orderByDesc("{$entries}.sequence")
            ->lockForUpdate()
            ->first(["{$entries}.sequence", "{$entries}.chain_hash"]);

        return $head;
    }

    protected static function registryKey(Connection $db, string $stream): string
    {
        return $db->getName().'|'.self::streamsTable().'|'.$stream;
    }

    /**
     * Remember that a stream's registry row was committed, so its next write
     * takes the single-statement path. Forgotten at a cap, as a worker may see
     * any number of streams.
     */
    public static function remember(string $key): void
    {
        if (count(self::$registered) >= self::REMEMBERED_STREAMS) {
            self::$registered = [];
        }

        self::$registered[$key] = true;
    }

    public static function forgetRegisteredStreams(): void
    {
        self::$registered = [];
    }

    /**
     * Record the stream in the registry unless it is there. True when this call
     * added it: the stream was not written to before.
     *
     * The insert ignores a duplicate and reads nothing first: on MySQL a
     * locking read of a name that is not there takes a gap lock, which two new
     * streams would then wait on each other for.
     */
    public static function registerStream(ConnectionInterface $db, string $stream): bool
    {
        return $db->table(self::streamsTable())
            ->insertOrIgnore(['stream' => $stream, 'created_at' => Carbon::now('UTC')]) === 1;
    }

    /**
     * Register the stream and lock its registry row until the transaction ends,
     * in one statement (an upsert that changes nothing). True when the row was
     * added, or - on a connection that counts matched rows - when it may have
     * been: the caller checks the entries before trusting it.
     *
     * One statement, not an insert that ignores a duplicate and then a locking
     * read: the ignored duplicate holds a shared lock, and two writers of one
     * stream upgrading it would deadlock.
     */
    public static function lockStream(ConnectionInterface $db, string $stream): bool
    {
        return $db->table(self::streamsTable())
            ->upsert([['stream' => $stream, 'created_at' => Carbon::now('UTC')]], ['stream'], ['stream']) === 1;
    }

    protected static function streamsTable(): string
    {
        return Config::string('chronicle.tables.streams', 'chronicle_streams');
    }

    /**
     * The PostgreSQL advisory lock statement that serialises appends to a
     * stream.
     *
     * Both forms compute the table's key in SQL (see LOCK_KEY), so a ledger in
     * a schema other than `public` locks only its own streams. The default
     * stream takes the single-key form, exactly as before streams, so writers
     * on either side of an upgrade still exclude each other. Every other
     * stream takes the two-key form (table, stream), which PostgreSQL keeps
     * apart from the single-key space: it cannot collide with the default
     * stream's lock, and two streams share a lock only when both 32-bit hashes
     * collide, which merely serialises them.
     *
     * @return array{sql: string, bindings: list<string>}
     */
    public static function advisoryLock(ConnectionInterface $db, string $stream): array
    {
        if (StreamName::isDefault($stream)) {
            return [
                'sql' => 'select pg_advisory_xact_lock(hashtext('.self::LOCK_KEY.'))',
                'bindings' => [self::table($db)],
            ];
        }

        return [
            'sql' => 'select pg_advisory_xact_lock(hashtext('.self::LOCK_KEY.'), hashtext(?))',
            'bindings' => [self::table($db), $stream],
        ];
    }

    /**
     * Name the PostgreSQL advisory lock is keyed on: the entries table the
     * connection resolves, prefix included, as `schema.table`. An advisory lock
     * is scoped to the database, not the schema, so two applications or two
     * Chronicle ledgers in one database, in one schema or in several, lock only
     * their own chains. A table in `public` keeps the bare name it was keyed on
     * before the schema was part of the key, so writers on an older release
     * still exclude newer ones during a deploy.
     *
     * @internal
     */
    public static function lockName(ConnectionInterface $db): string
    {
        /** @var object{name: string} $row */
        $row = $db->selectOne('select '.self::LOCK_KEY.' as name', [self::table($db)]);

        return $row->name;
    }

    /**
     * The entries table as the connection writes it in SQL: prefixed and quoted,
     * with its schema if the configured name has one, else found on the
     * connection's search_path.
     */
    private static function table(ConnectionInterface $db): string
    {
        $table = Config::string('chronicle.tables.entries', 'chronicle_entries');

        return $db instanceof Connection ? $db->getQueryGrammar()->wrapTable($table) : $table;
    }
}
