<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds named streams: one hash chain per stream instead of one per database.
 *
 * - entries and checkpoints get a `stream` column, `default` for every row that
 *   exists. The default stream is the single chain of a ledger without streams,
 *   with the same genesis and hash inputs, so nothing is re-hashed and the
 *   ledger verifies as before.
 * - verification_runs get the column too (progress is kept per stream), and
 *   legal holds a nullable one (no stream: the hold covers every stream).
 * - entries.sequence is unique per stream, not per table: the single unique
 *   index on `sequence` becomes a unique index on (stream, sequence).
 *   `chain_hash` stays unique across the table - a stream's genesis is seeded
 *   from its name and each payload carries a unique id, so hashes of different
 *   streams never repeat, and a checkpoint can still find its head by hash.
 *
 * The column carries a constant default, so adding it is a metadata-only change
 * on PostgreSQL 11+ and MySQL 8.0.12+ (no table rewrite). On the entries table
 * it is added as the last column for that reason: MySQL before 8.0.29 adds a
 * column instantly only at the end of a table. The checkpoints table is small,
 * and keeps the column next to `chain_hash`. The new unique index is
 * built before the old one is dropped, so the table is never without one; on
 * PostgreSQL it is built CONCURRENTLY, which is why this migration does not run
 * in a transaction. Every step checks what exists first, so a failed run can
 * simply be run again - after dropping an INVALID index a failed concurrent build
 * may have left behind.
 */
return new class extends Migration
{
    /**
     * CREATE INDEX CONCURRENTLY cannot run inside a transaction.
     */
    public $withinTransaction = false;

    /**
     * The database connection to use.
     *
     * Reads from config so Chronicle can use a dedicated connection.
     */
    public function getConnection(): ?string
    {
        $configured = Config::get('chronicle.connection');

        return is_string($configured) && $configured !== '' ? $configured : null;
    }

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $entries = Config::string('chronicle.tables.entries', 'chronicle_entries');
        $checkpoints = Config::string('chronicle.tables.checkpoints', 'chronicle_checkpoints');
        $runs = Config::string('chronicle.tables.verification_runs', 'chronicle_verification_runs');
        $holds = Config::string('chronicle.tables.legal_holds', 'chronicle_legal_holds');
        $schema = Schema::connection($this->getConnection());

        if (! $schema->hasColumn($entries, 'stream')) {
            // Appended as the last column: MySQL 8.0.12 to 8.0.28 can only add a
            // column instantly at the end of the table, and rebuild the table
            // for one placed with after().
            $schema->table($entries, function (Blueprint $table) {
                $this->streamColumn($table);
            });
        }

        if (! $schema->hasColumn($checkpoints, 'stream')) {
            $schema->table($checkpoints, function (Blueprint $table) {
                $this->streamColumn($table)->after('chain_hash');
            });
        }

        if (! $this->hasIndex($checkpoints, "{$checkpoints}_stream_created_at_index")) {
            $schema->table($checkpoints, function (Blueprint $table) use ($checkpoints) {
                $table->index(['stream', 'created_at'], "{$checkpoints}_stream_created_at_index");
            });
        }

        if ($schema->hasTable($runs) && ! $schema->hasColumn($runs, 'stream')) {
            $schema->table($runs, function (Blueprint $table) {
                $this->streamColumn($table);
            });
        }

        if ($schema->hasTable($holds) && ! $schema->hasColumn($holds, 'stream')) {
            $schema->table($holds, function (Blueprint $table) {
                $this->streamColumn($table, nullable: true);
            });
        }

        $this->createStreamSequenceIndex($entries);

        if ($this->hasIndex($entries, "{$entries}_sequence_unique")) {
            $schema->table($entries, function (Blueprint $table) use ($entries) {
                $table->dropUnique("{$entries}_sequence_unique");
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * Refuses while a stream other than `default` holds entries: their
     * sequences repeat the default stream's, so the table-wide unique index
     * cannot come back, and folding them into one chain would break every hash.
     */
    public function down(): void
    {
        $entries = Config::string('chronicle.tables.entries', 'chronicle_entries');
        $checkpoints = Config::string('chronicle.tables.checkpoints', 'chronicle_checkpoints');
        $runs = Config::string('chronicle.tables.verification_runs', 'chronicle_verification_runs');
        $holds = Config::string('chronicle.tables.legal_holds', 'chronicle_legal_holds');
        $connection = $this->getConnection();
        $schema = Schema::connection($connection);

        if ($schema->hasColumn($entries, 'stream')) {
            $others = DB::connection($connection)->table($entries)->where('stream', '!=', 'default')->exists()
                || DB::connection($connection)->table($checkpoints)->where('stream', '!=', 'default')->exists();

            if ($others) {
                throw new RuntimeException(
                    'Cannot roll back the Chronicle streams migration: streams other than "default" hold entries or checkpoints.'
                );
            }

            if (! $this->hasIndex($entries, "{$entries}_sequence_unique")) {
                $schema->table($entries, function (Blueprint $table) use ($entries) {
                    $table->unique('sequence', "{$entries}_sequence_unique");
                });
            }

            if ($this->hasIndex($entries, "{$entries}_stream_sequence_unique")) {
                // A plain index drop: on PostgreSQL the concurrent build made a
                // unique index, not a constraint, which dropUnique() would look for.
                $schema->table($entries, function (Blueprint $table) use ($entries) {
                    $table->dropIndex("{$entries}_stream_sequence_unique");
                });
            }

            $schema->table($entries, function (Blueprint $table) {
                $table->dropColumn('stream');
            });
        }

        if ($schema->hasColumn($checkpoints, 'stream')) {
            $schema->table($checkpoints, function (Blueprint $table) use ($checkpoints) {
                $table->dropIndex("{$checkpoints}_stream_created_at_index");
            });

            $schema->table($checkpoints, function (Blueprint $table) {
                $table->dropColumn('stream');
            });
        }

        foreach ([$runs, $holds] as $table) {
            if ($schema->hasTable($table) && $schema->hasColumn($table, 'stream')) {
                $schema->table($table, function (Blueprint $blueprint) {
                    $blueprint->dropColumn('stream');
                });
            }
        }
    }

    /**
     * The `stream` column. MySQL and MariaDB compare strings case-insensitively
     * by default, which would make `Tenant:1` and `tenant:1` one stream to the
     * database and two to the hash chain, so the column is binary there.
     */
    protected function streamColumn(Blueprint $table, bool $nullable = false): ColumnDefinition
    {
        $column = $table->string('stream', 100);

        if (in_array($this->driver(), ['mysql', 'mariadb'], true)) {
            $column->collation('utf8mb4_bin');
        }

        return $nullable ? $column->nullable() : $column->default('default');
    }

    /**
     * Build the unique (stream, sequence) index. On PostgreSQL that is a
     * concurrent build, which blocks neither readers nor writers; elsewhere a
     * plain index, which MySQL builds in place while writes continue.
     */
    protected function createStreamSequenceIndex(string $entries): void
    {
        $index = "{$entries}_stream_sequence_unique";

        if ($this->driver() !== 'pgsql') {
            if (! $this->hasIndex($entries, $index)) {
                Schema::connection($this->getConnection())->table($entries, function (Blueprint $table) use ($index) {
                    $table->unique(['stream', 'sequence'], $index);
                });
            }

            return;
        }

        $db = DB::connection($this->getConnection());
        $grammar = $db->getSchemaGrammar();
        $quotedIndex = $grammar->wrap($index);

        // A concurrent build that failed leaves an INVALID index behind, which
        // IF NOT EXISTS would then skip. Drop it so the build starts over. The
        // index is looked up the way the statements below name it, on the
        // connection's search_path: another schema of the database may hold a
        // ledger with an index of the same name, which is not this one.
        $invalid = $db->selectOne(
            'select 1 from pg_index i where i.indexrelid = to_regclass(?) and not i.indisvalid',
            [$quotedIndex],
        );

        if ($invalid !== null) {
            $db->statement('drop index if exists '.$quotedIndex);
        }

        // CONCURRENTLY is refused inside a transaction, which a caller that runs
        // this migration within its own gets: it builds a plain index there.
        $db->statement(sprintf(
            'create unique index %sif not exists %s on %s (%s, %s)',
            $db->transactionLevel() > 0 ? '' : 'concurrently ',
            $quotedIndex,
            $grammar->wrapTable($entries),
            $grammar->wrap('stream'),
            $grammar->wrap('sequence'),
        ));
    }

    protected function hasIndex(string $table, string $index): bool
    {
        foreach (Schema::connection($this->getConnection())->getIndexes($table) as $existing) {
            if ($existing['name'] === $index) {
                return true;
            }
        }

        return false;
    }

    protected function driver(): string
    {
        return DB::connection($this->getConnection())->getDriverName();
    }
};
