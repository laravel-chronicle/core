<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function streamsMigrationFile(): Migration
{
    /** @var Migration $migration */
    $migration = require __DIR__.'/../../../database/migrations/2026_06_06_000008_add_stream_to_chronicle_tables.php';

    return $migration;
}

/**
 * @return array<string, array{columns: list<string>, unique: bool}>
 */
function indexesOf(string $table): array
{
    $indexes = [];

    foreach (Schema::getIndexes($table) as $index) {
        $indexes[$index['name']] = ['columns' => $index['columns'], 'unique' => $index['unique']];
    }

    return $indexes;
}

function rawEntry(string $stream, int $sequence, ?string $chainHash = null): array
{
    return [
        'id' => (string) Str::ulid(),
        'actor_type' => 'system',
        'actor_id' => 'system',
        'action' => 'raw.event',
        'subject_type' => 'system',
        'subject_id' => 'ledger',
        'payload' => '{}',
        'payload_hash' => hash('sha256', '{}'),
        'chain_hash' => $chainHash ?? hash('sha256', $stream.$sequence),
        'stream' => $stream,
        'sequence' => $sequence,
        'created_at' => now(),
    ];
}

it('adds the stream columns, defaulting to the default stream', function () {
    foreach (['chronicle_entries', 'chronicle_checkpoints', 'chronicle_verification_runs'] as $table) {
        expect(Schema::hasColumn($table, 'stream'))->toBeTrue("$table.stream");
    }

    $column = collect(Schema::getColumns('chronicle_entries'))->firstWhere('name', 'stream');

    expect($column['nullable'])->toBeFalse()
        ->and($column['default'])->toContain('default');

    $holds = collect(Schema::getColumns('chronicle_legal_holds'))->firstWhere('name', 'stream');

    expect($holds['nullable'])->toBeTrue();
});

it('makes sequence unique per stream and keeps chain_hash unique across the table', function () {
    $indexes = indexesOf('chronicle_entries');

    expect($indexes)->toHaveKey('chronicle_entries_stream_sequence_unique')
        ->and($indexes['chronicle_entries_stream_sequence_unique'])->toBe(['columns' => ['stream', 'sequence'], 'unique' => true])
        ->and($indexes)->not->toHaveKey('chronicle_entries_sequence_unique')
        ->and($indexes['chronicle_entries_chain_hash_unique']['unique'])->toBeTrue();
});

it('indexes the checkpoints of a stream by date', function () {
    expect(indexesOf('chronicle_checkpoints')['chronicle_checkpoints_stream_created_at_index']['columns'])->toBe(['stream', 'created_at']);
});

it('lets two streams share a sequence number, and refuses a repeat within one', function () {
    DB::table('chronicle_entries')->insert(rawEntry('tenant:1', 1));
    DB::table('chronicle_entries')->insert(rawEntry('tenant:2', 1));

    // In a savepoint, so PostgreSQL does not abort the test's own transaction.
    expect(fn () => DB::transaction(fn () => DB::table('chronicle_entries')->insert(rawEntry('tenant:1', 1))))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('refuses a chain hash that repeats across streams', function () {
    DB::table('chronicle_entries')->insert(rawEntry('tenant:1', 1, str_repeat('a', 64)));

    expect(fn () => DB::transaction(fn () => DB::table('chronicle_entries')->insert(rawEntry('tenant:2', 1, str_repeat('a', 64)))))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('rolls back to the single-chain schema while only the default stream exists', function () {
    DB::table('chronicle_entries')->insert(rawEntry('default', 1));

    dropEntryDateIndex();
    streamsMigrationFile()->down();

    $indexes = indexesOf('chronicle_entries');

    expect(Schema::hasColumn('chronicle_entries', 'stream'))->toBeFalse()
        ->and(Schema::hasColumn('chronicle_checkpoints', 'stream'))->toBeFalse()
        ->and(Schema::hasColumn('chronicle_verification_runs', 'stream'))->toBeFalse()
        ->and(Schema::hasColumn('chronicle_legal_holds', 'stream'))->toBeFalse()
        ->and($indexes)->toHaveKey('chronicle_entries_sequence_unique')
        ->and($indexes)->not->toHaveKey('chronicle_entries_stream_sequence_unique')
        ->and(DB::table('chronicle_entries')->count())->toBe(1);

    streamsMigrationFile()->up();

    expect(Schema::hasColumn('chronicle_entries', 'stream'))->toBeTrue()
        ->and(DB::table('chronicle_entries')->value('stream'))->toBe('default');
});

it('refuses to roll back while another stream holds entries', function () {
    DB::table('chronicle_entries')->insert(rawEntry('tenant:1', 1));

    dropEntryDateIndex();
    streamsMigrationFile()->down();
})->throws(RuntimeException::class, 'streams other than "default"');
