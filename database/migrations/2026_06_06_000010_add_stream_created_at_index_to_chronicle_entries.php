<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes the entries of a stream by date.
 *
 * Statistics of one stream over a date range read the stream's entries in date
 * order from this index instead of reading every entry of the stream, or every
 * entry of the range, and discarding the rest.
 *
 * On PostgreSQL the index is built CONCURRENTLY, which blocks neither readers
 * nor writers; that is why this migration does not run in a transaction. A
 * failed build can simply be run again.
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
        $index = "{$entries}_stream_created_at_index";

        if ($this->driver() !== 'pgsql') {
            if (! $this->hasIndex($entries, $index)) {
                Schema::connection($this->getConnection())->table($entries, function (Blueprint $table) use ($index) {
                    $table->index(['stream', 'created_at'], $index);
                });
            }

            return;
        }

        $db = DB::connection($this->getConnection());
        $grammar = $db->getSchemaGrammar();

        // A concurrent build that failed leaves an INVALID index behind, which
        // IF NOT EXISTS would then skip. Drop it so the build starts over. The
        // index is looked up the way the statements below name it, on the
        // connection's search_path: another schema of the database may hold a
        // ledger with an index of the same name, which is not this one.
        $invalid = $db->selectOne(
            'select 1 from pg_index i where i.indexrelid = to_regclass(?) and not i.indisvalid',
            [$grammar->wrap($index)],
        );

        if ($invalid !== null) {
            $db->statement('drop index if exists '.$grammar->wrap($index));
        }

        // CONCURRENTLY is refused inside a transaction, which a caller that runs
        // this migration within its own gets: it builds a plain index there.
        $db->statement(sprintf(
            'create index %sif not exists %s on %s (%s, %s)',
            $db->transactionLevel() > 0 ? '' : 'concurrently ',
            $grammar->wrap($index),
            $grammar->wrapTable($entries),
            $grammar->wrap('stream'),
            $grammar->wrap('created_at'),
        ));
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $entries = Config::string('chronicle.tables.entries', 'chronicle_entries');
        $index = "{$entries}_stream_created_at_index";

        if ($this->hasIndex($entries, $index)) {
            Schema::connection($this->getConnection())->table($entries, function (Blueprint $table) use ($index) {
                $table->dropIndex($index);
            });
        }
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
