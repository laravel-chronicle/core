<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Entry\PendingEntry;
use Chronicle\Events\EntryRejected;
use Chronicle\Exceptions\StreamsNotMigratedException;
use Chronicle\Exports\ExportManager;
use Chronicle\Facades\Chronicle;
use Chronicle\Hashing\ChainHasher;
use Chronicle\Jobs\PersistChronicleEntryJob;
use Chronicle\Pipeline\ChainHashEntry;
use Chronicle\Reports\ComplianceReport;
use Chronicle\Storage\DatabaseDriver;
use Chronicle\Streams\StreamSchema;
use Chronicle\Verification\CheckpointChainVerifier;
use Chronicle\Verification\EntryVerifier;
use Chronicle\Verification\IntegrityVerifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * The new code on the old schema: a deploy that switches the code first and
 * migrates afterwards. The default stream must keep recording, as the single
 * chain the ledger had before streams; a named stream must say what to run.
 */

const STREAM_MIGRATIONS = [
    '2026_06_06_000008_add_stream_to_chronicle_tables.php',
    '2026_06_06_000009_create_chronicle_streams_table.php',
    '2026_06_06_000010_add_stream_created_at_index_to_chronicle_entries.php',
];

function streamMigration(string $file): Migration
{
    /** @var Migration $migration */
    $migration = require __DIR__.'/../../../database/migrations/'.$file;

    return $migration;
}

/**
 * Roll the streams migrations back, down to and including the given one.
 */
function rollBackStreamMigrations(int $downTo = 0): void
{
    foreach (array_reverse(array_slice(STREAM_MIGRATIONS, $downTo)) as $file) {
        streamMigration($file)->down();
    }

    leaveTransactionEndedBySchemaChange();
}

/**
 * MySQL and MariaDB commit the open transaction on a schema change, and the
 * connection still counts the one the test runs in: a rollback to a savepoint
 * of it would then fail. Bring the count back to what the database has.
 */
function leaveTransactionEndedBySchemaChange(): void
{
    $db = DB::connection();

    if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
        return;
    }

    while ($db->transactionLevel() > 0) {
        $db->rollBack();
    }
}

function runStreamMigrations(): void
{
    foreach (STREAM_MIGRATIONS as $file) {
        streamMigration($file)->up();
    }

    leaveTransactionEndedBySchemaChange();
}

function recordBeforeMigration(string $action, ?string $stream = null): void
{
    ($stream === null ? Chronicle::record() : Chronicle::stream($stream)->record())
        ->actor('system')
        ->action($action)
        ->subject(ref('ledger'))
        ->commit();
}

beforeEach(function () {
    $this->useEloquentDriver();
    ChainHashEntry::forgetRegisteredStreams();

    recordBeforeMigration('before.rollback');
});

afterEach(function () {
    // Teardown rolls every migration back on a real database: give it the
    // schema it expects.
    runStreamMigrations();
});

it('keeps recording to the default stream on a ledger without any streams migration', function () {
    rollBackStreamMigrations();

    expect(Schema::hasColumn('chronicle_entries', 'stream'))->toBeFalse()
        ->and(Schema::hasTable('chronicle_streams'))->toBeFalse();

    recordBeforeMigration('code.first');
    recordBeforeMigration('code.second');

    $rows = DB::table('chronicle_entries')->orderBy('sequence')->get(['action', 'sequence', 'chain_hash', 'payload_hash'])->all();

    expect(array_column($rows, 'action'))->toBe(['before.rollback', 'code.first', 'code.second'])
        ->and(array_map(fn (object $row): int => (int) $row->sequence, $rows))->toBe([1, 2, 3])
        ->and($rows[1]->chain_hash)->toBe((new ChainHasher)->hash($rows[0]->chain_hash, $rows[1]->payload_hash))
        ->and($rows[2]->chain_hash)->toBe((new ChainHasher)->hash($rows[1]->chain_hash, $rows[2]->payload_hash));

    // Migrating afterwards: what was written in between is the default stream.
    runStreamMigrations();

    recordBeforeMigration('after.migration');

    $verification = app(IntegrityVerifier::class)->verify();

    expect($verification->isValid())->toBeTrue()
        ->and($verification->checked())->toBe(4)
        ->and(Entry::query()->where('stream', 'default')->count())->toBe(4)
        ->and(Chronicle::streams())->toBe(['default']);
});

it('keeps recording to the default stream while only the registry is missing', function () {
    rollBackStreamMigrations(downTo: 1);

    expect(Schema::hasColumn('chronicle_entries', 'stream'))->toBeTrue()
        ->and(Schema::hasTable('chronicle_streams'))->toBeFalse();

    recordBeforeMigration('code.first');

    expect(Entry::query()->orderBy('sequence')->pluck('action')->all())->toBe(['before.rollback', 'code.first'])
        ->and(Entry::query()->orderBy('sequence')->pluck('stream')->all())->toBe(['default', 'default']);

    runStreamMigrations();

    recordBeforeMigration('after.migration');

    expect(app(IntegrityVerifier::class)->verify()->isValid())->toBeTrue()
        ->and(app(IntegrityVerifier::class)->verify()->checked())->toBe(3)
        ->and(Chronicle::streams())->toBe(['default']);
});

it('refuses a named stream before the migrations ran, naming the ones to run', function (int $downTo, array $named, array $notNamed) {
    rollBackStreamMigrations($downTo);

    Event::fake([EntryRejected::class]);

    $thrown = null;

    try {
        recordBeforeMigration('tenant.write', 'tenant:1');
    } catch (StreamsNotMigratedException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown->getMessage())->toContain('tenant:1', 'php artisan migrate', ...$named)
        ->and($thrown->getMessage())->not->toContain(...($notNamed === [] ? ['SQLSTATE'] : $notNamed))
        ->and($thrown->getMessage())->not->toContain('SQLSTATE')
        // The database's own error stays attached for whoever debugs it.
        ->and($thrown->getPrevious())->toBeInstanceOf(QueryException::class)
        ->and(DB::table('chronicle_entries')->pluck('action')->all())->toBe(['before.rollback']);

    Event::assertDispatched(EntryRejected::class);
})->with([
    'no streams migration' => [0, ['add_stream_to_chronicle_tables', 'create_chronicle_streams_table'], []],
    'registry missing' => [1, ['create_chronicle_streams_table'], ['add_stream_to_chronicle_tables']],
]);

it('keeps the caller\'s transaction usable and its work in place', function (int $downTo) {
    rollBackStreamMigrations($downTo);

    DB::transaction(function () {
        DB::table('chronicle_legal_holds')->insert([
            'id' => '01hzzzzzzzzzzzzzzzzzzzzzzz',
            'subject_type' => 'user',
            'subject_id' => '1',
            'reason' => 'caller work',
            'placed_at' => now(),
        ]);

        recordBeforeMigration('code.first');

        try {
            recordBeforeMigration('tenant.write', 'tenant:1');
        } catch (StreamsNotMigratedException) {
            //
        }

        recordBeforeMigration('code.second');
    });

    expect(DB::table('chronicle_entries')->orderBy('sequence')->pluck('action')->all())
        ->toBe(['before.rollback', 'code.first', 'code.second'])
        ->and(DB::table('chronicle_legal_holds')->count())->toBe(1);
})->with([
    'no streams migration' => [0],
    'registry missing' => [1],
]);

it('persists a queued entry of the default stream before the migrations ran', function (int $downTo) {
    rollBackStreamMigrations($downTo);

    $job = new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => 'default']);
    $job->handle(app(ChainHashEntry::class), app(DatabaseDriver::class));

    $rows = DB::table('chronicle_entries')->orderBy('sequence')->get(['sequence', 'chain_hash', 'payload_hash'])->all();

    expect($rows)->toHaveCount(2)
        ->and((int) $rows[1]->sequence)->toBe(2)
        ->and($rows[1]->chain_hash)->toBe((new ChainHasher)->hash($rows[0]->chain_hash, $rows[1]->payload_hash));
})->with([
    'no streams migration' => [0],
    'registry missing' => [1],
]);

it('fails a queued entry of a named stream with the migrations to run', function () {
    rollBackStreamMigrations();

    $job = new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => 'tenant:1']);

    expect(fn () => $job->handle(app(ChainHashEntry::class), app(DatabaseDriver::class)))
        ->toThrow(StreamsNotMigratedException::class, 'add_stream_to_chronicle_tables')
        ->and(DB::table('chronicle_entries')->count())->toBe(1);
});

it('starts over on the migrated schema when a migration ran while the entry was on its way', function () {
    $db = DB::connection();

    $entry = new PendingEntry(validEntryPayload());
    $entry->setPayload(['action' => 'mid.migration']);
    $entry->setPayloadHash(str_repeat('a', 64));

    // What an earlier pass saw; the migrations ran since.
    $entry->onStreamSchema(new StreamSchema(streamColumn: false, registry: false));

    $stored = StreamSchema::writing($db, $entry, fn (): Entry => $db->transaction(
        fn (): Entry => app(DatabaseDriver::class)->store(app(ChainHashEntry::class)->process($entry)->toDatabasePayload())
    ));

    expect($entry->streamSchema())->toBeNull()
        ->and((int) $stored->sequence)->toBe(2)
        ->and(DB::table('chronicle_entries')->where('id', $stored->id)->value('stream'))->toBe('default')
        ->and(Chronicle::streams())->toBe(['default']);
});

it('still records when both migrations ran, one after the other, while the entry was on its way', function () {
    rollBackStreamMigrations();

    $db = DB::connection();

    $entry = new PendingEntry(validEntryPayload());
    $entry->setPayload(['action' => 'mid.both.migrations']);
    $entry->setPayloadHash(str_repeat('a', 64));

    $passes = 0;

    $stored = StreamSchema::writing($db, $entry, function () use ($db, $entry, &$passes): Entry {
        $passes++;

        // Each migration lands just as the write falls back to the schema
        // it saw without it.
        if ($passes === 2) {
            streamMigration(STREAM_MIGRATIONS[0])->up();
            leaveTransactionEndedBySchemaChange();
        }

        if ($passes === 4) {
            streamMigration(STREAM_MIGRATIONS[1])->up();
            streamMigration(STREAM_MIGRATIONS[2])->up();
            leaveTransactionEndedBySchemaChange();
        }

        return $db->transaction(
            fn (): Entry => app(DatabaseDriver::class)->store(app(ChainHashEntry::class)->process($entry)->toDatabasePayload())
        );
    });

    // PostgreSQL orders a stream's writers with an advisory lock and reads
    // the registry only for a stream's first entry, so a ledger that has
    // entries never meets the missing registry there: the write that follows
    // the column migration already succeeds, and the registry comes after.
    if ($db->getDriverName() === 'pgsql') {
        expect($passes)->toBe(3);

        streamMigration(STREAM_MIGRATIONS[1])->up();
        streamMigration(STREAM_MIGRATIONS[2])->up();
    } else {
        expect($passes)->toBe(5);
    }

    expect($entry->streamSchema())->toBeNull()
        ->and((int) $stored->sequence)->toBe(2)
        ->and(DB::table('chronicle_entries')->where('id', $stored->id)->value('stream'))->toBe('default')
        ->and(Chronicle::streams())->toBe(['default']);
});

it('inspects nothing and rethrows a database error on a migrated ledger', function () {
    $db = DB::connection();
    $entry = new PendingEntry(validEntryPayload());

    expect(fn () => StreamSchema::writing($db, $entry, fn () => $db->transaction(fn () => $db->select('select * from chronicle_no_such_table'))))
        ->toThrow(QueryException::class, 'chronicle_no_such_table')
        ->and($entry->streamSchema())->toBeNull();
});

/*
 * Reading the ledger before the stream column is there. On SQLite a filter on
 * the missing column compares the text 'stream' and finds nothing, so a
 * verifier passed without reading an entry (#329). PostgreSQL and MySQL
 * stopped with a raw database error.
 */

/**
 * @return array{Checkpoint, string, string}
 */
function ledgerToReadBeforeMigration(): array
{
    recordBeforeMigration('ledger.second');
    $checkpoint = app(CheckpointCreator::class)->create();
    $path = sys_get_temp_dir().'/chronicle-unmigrated-'.Str::uuid();

    return [$checkpoint, (string) Entry::query()->orderBy('sequence')->value('id'), $path];
}

it('refuses to verify, export or report before the stream column is there, naming the migrations to run', function (Closure $read) {
    [$checkpoint, $id, $path] = ledgerToReadBeforeMigration();

    rollBackStreamMigrations();

    try {
        expect(fn () => $read($checkpoint, $id, $path))->toThrow(
            StreamsNotMigratedException::class,
            'Chronicle cannot read the ledger: the [add_stream_to_chronicle_tables] and [create_chronicle_streams_table] migrations have not run yet.',
        );
    } finally {
        File::deleteDirectory($path);
    }
})->with([
    'verify' => [fn () => app(IntegrityVerifier::class)->verify()],
    'verifyRetained' => [fn () => app(IntegrityVerifier::class)->verifyRetained()],
    'verifyFrom' => [fn (Checkpoint $checkpoint) => app(IntegrityVerifier::class)->verifyFrom($checkpoint)],
    'verifyRemaining' => [fn (Checkpoint $checkpoint) => app(IntegrityVerifier::class)->verifyRemaining($checkpoint, 1)],
    'verifySegment' => [fn (Checkpoint $checkpoint) => app(IntegrityVerifier::class)->verifySegment(ChainHasher::genesis(), 0, 2, $checkpoint->chain_hash)],
    'verifyEntryRange' => [fn () => app(IntegrityVerifier::class)->verifyEntryRange(1, 2)],
    'checkpoint chain' => [fn () => app(CheckpointChainVerifier::class)->verify()],
    'one entry' => [fn (Checkpoint $checkpoint, string $id) => app(EntryVerifier::class)->verify($id)],
    'export' => [fn (Checkpoint $checkpoint, string $id, string $path) => app(ExportManager::class)->export($path)],
    'report' => [fn (Checkpoint $checkpoint, string $id, string $path) => app(ComplianceReport::class)->generate($path.'.html')],
]);

it('names only the stream column migration when the registry is there', function () {
    ledgerToReadBeforeMigration();

    // The index on (stream, created_at) goes first: the column cannot be dropped under it.
    streamMigration(STREAM_MIGRATIONS[2])->down();
    streamMigration(STREAM_MIGRATIONS[0])->down();
    leaveTransactionEndedBySchemaChange();

    expect(Schema::hasTable('chronicle_streams'))->toBeTrue();

    expect(fn () => app(IntegrityVerifier::class)->verify())->toThrow(
        StreamsNotMigratedException::class,
        'Chronicle cannot read the ledger: the [add_stream_to_chronicle_tables] migration has not run yet.',
    );
});

it('verifies and exports while only the registry is missing', function () {
    [, , $path] = ledgerToReadBeforeMigration();

    rollBackStreamMigrations(downTo: 1);

    try {
        $verification = app(IntegrityVerifier::class)->verify();

        expect($verification->isValid())->toBeTrue()
            ->and($verification->checked())->toBe(2)
            ->and(app(CheckpointChainVerifier::class)->verify()->isValid())->toBeTrue()
            ->and(app(ExportManager::class)->export($path)->entryCount)->toBe(2);
    } finally {
        File::deleteDirectory($path);
    }
});
