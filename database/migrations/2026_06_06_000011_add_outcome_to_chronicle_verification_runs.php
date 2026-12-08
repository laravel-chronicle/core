<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a verification run record a failure, not only a success.
 *
 * The existing `status` column carries the outcome: `completed` (the only value
 * written until now) means the run passed, so every row that exists keeps its
 * meaning, and a failed run is `failed`. The new columns say when the run
 * started and finished and, for a failure, why and where: the verifier's failure
 * code, the id of the entry (or checkpoint) it stopped at and that entry's
 * sequence. Nothing of an entry's payload is kept.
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
        $table = Config::string('chronicle.tables.verification_runs', 'chronicle_verification_runs');
        $schema = Schema::connection($this->getConnection());

        if (! $schema->hasTable($table)) {
            return;
        }

        $schema->table($table, function (Blueprint $t) use ($schema, $table) {
            if (! $schema->hasColumn($table, 'started_at')) {
                $t->timestamp('started_at')->nullable();
            }

            if (! $schema->hasColumn($table, 'finished_at')) {
                $t->timestamp('finished_at')->nullable();
            }

            if (! $schema->hasColumn($table, 'failure_code')) {
                $t->string('failure_code')->nullable();
            }

            if (! $schema->hasColumn($table, 'failure_id')) {
                $t->string('failure_id', 64)->nullable();
            }

            if (! $schema->hasColumn($table, 'failure_sequence')) {
                $t->unsignedBigInteger('failure_sequence')->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     *
     * Rows stay: a failed run keeps its `failed` status, so it is still not
     * mistaken for a success.
     */
    public function down(): void
    {
        $table = Config::string('chronicle.tables.verification_runs', 'chronicle_verification_runs');
        $schema = Schema::connection($this->getConnection());

        if (! $schema->hasTable($table)) {
            return;
        }

        $columns = array_values(array_filter(
            ['started_at', 'finished_at', 'failure_code', 'failure_id', 'failure_sequence'],
            fn (string $column): bool => $schema->hasColumn($table, $column),
        ));

        if ($columns !== []) {
            $schema->table($table, function (Blueprint $t) use ($columns) {
                $t->dropColumn($columns);
            });
        }
    }
};
