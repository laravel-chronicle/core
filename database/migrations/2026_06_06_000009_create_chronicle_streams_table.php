<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the stream registry: one row per stream, written the first time the
 * stream is.
 *
 * The registry answers "which streams exist" with a read of a table the size of
 * the streams, not of the ledger: listing streams no longer scans the whole
 * entries index. It also gives a brand-new stream a row to lock on MySQL, where
 * the first write to a stream otherwise holds only a gap in an index.
 *
 * Streams that exist already are copied in: every stream of the entries and of
 * the checkpoints, dated by its oldest entry (or checkpoint). The copy skips
 * names that are registered, so running it again - or on a table that writers
 * have started to fill - is harmless.
 */
return new class extends Migration
{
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
        $connection = $this->getConnection();
        $streams = Config::string('chronicle.tables.streams', 'chronicle_streams');
        $schema = Schema::connection($connection);

        if (! $schema->hasTable($streams)) {
            $schema->create($streams, function (Blueprint $table) {
                $column = $table->string('stream', 100);

                // As on the entries: MySQL compares strings case-insensitively by
                // default, which would merge `Tenant:1` and `tenant:1` here.
                if (in_array($this->driver(), ['mysql', 'mariadb'], true)) {
                    $column->collation('utf8mb4_bin');
                }

                $column->primary();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        $this->backfill($streams);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists(Config::string('chronicle.tables.streams', 'chronicle_streams'));
    }

    /**
     * Register every stream that has entries or checkpoints.
     */
    protected function backfill(string $streams): void
    {
        $db = DB::connection($this->getConnection());

        /** @var array<string, string|null> $found */
        $found = [];

        foreach ([
            Config::string('chronicle.tables.entries', 'chronicle_entries'),
            Config::string('chronicle.tables.checkpoints', 'chronicle_checkpoints'),
        ] as $table) {
            foreach ($db->table($table)->selectRaw('stream, MIN(created_at) as first_at')->groupBy('stream')->get() as $row) {
                /** @var string $name */
                $name = $row->stream;
                /** @var string|null $first */
                $first = $row->first_at;

                if (! array_key_exists($name, $found) || ($first !== null && ($found[$name] === null || $first < $found[$name]))) {
                    $found[$name] = $first;
                }
            }
        }

        $rows = [];

        foreach ($found as $name => $first) {
            $rows[] = ['stream' => $name, 'created_at' => $first ?? Carbon::now('UTC')];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $db->table($streams)->insertOrIgnore($chunk);
        }
    }

    protected function driver(): string
    {
        return DB::connection($this->getConnection())->getDriverName();
    }
};
