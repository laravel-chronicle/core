<?php

declare(strict_types=1);

use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Facades\Chronicle;
use Chronicle\Pipeline\ChainHashEntry;
use Chronicle\Storage\QueuedDriver;
use Chronicle\Tests\Fakes\Streams\TenantStreamResolver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

function registryMigration(): Migration
{
    /** @var Migration $migration */
    $migration = require __DIR__.'/../../../database/migrations/2026_06_06_000009_create_chronicle_streams_table.php';

    return $migration;
}

function entryIndexMigration(): Migration
{
    /** @var Migration $migration */
    $migration = require __DIR__.'/../../../database/migrations/2026_06_06_000010_add_stream_created_at_index_to_chronicle_entries.php';

    return $migration;
}

/**
 * @return list<string>
 */
function registeredStreams(): array
{
    return DB::table('chronicle_streams')->orderBy('stream')->pluck('stream')->all();
}

beforeEach(function () {
    $this->useEloquentDriver();

    ChainHashEntry::forgetRegisteredStreams();

    TenantStreamResolver::$current = null;
    TenantStreamResolver::$seen = null;
});

it('registers a stream the first time it is written, once', function () {
    expect(registeredStreams())->toBe([]);

    recordInStream('tenant:1');

    $first = DB::table('chronicle_streams')->where('stream', 'tenant:1')->first();

    expect($first)->not->toBeNull();

    Carbon::setTestNow(Carbon::now()->addHour());

    recordInStream('tenant:1');
    recordInStream('tenant:2');

    Carbon::setTestNow();

    expect(registeredStreams())->toBe(['tenant:1', 'tenant:2'])
        ->and(DB::table('chronicle_streams')->where('stream', 'tenant:1')->value('created_at'))->toBe($first->created_at);
});

it('registers the default stream when it is first written', function () {
    Chronicle::record()->actor('system')->action('plain.event')->subject(ref('ledger'))->commit();

    expect(registeredStreams())->toBe(['default']);
});

it('registers the stream a resolver chooses', function () {
    config(['chronicle.streams.resolver' => TenantStreamResolver::class]);
    TenantStreamResolver::$current = 'tenant:9';

    Chronicle::record()->actor('system')->action('plain.event')->subject(ref('ledger'))->commit();

    expect(registeredStreams())->toBe(['tenant:9']);
});

it('registers the stream of an entry written through the queue', function () {
    config(['queue.default' => 'sync']);
    app('chronicle')->swapDriver(app(QueuedDriver::class));

    recordInStream('tenant:7');

    expect(registeredStreams())->toBe(['tenant:7'])
        ->and(Chronicle::streams())->toBe(['tenant:7']);
});

it('registers a stream once however often, and from however many writers, it is registered', function () {
    $db = DB::connection();

    expect(ChainHashEntry::registerStream($db, 'tenant:1'))->toBeTrue()
        ->and(ChainHashEntry::registerStream($db, 'tenant:1'))->toBeFalse()
        ->and(ChainHashEntry::registerStream($db, 'tenant:1'))->toBeFalse()
        ->and(registeredStreams())->toBe(['tenant:1']);
});

it('does not keep the registration of a write that was rolled back', function () {
    try {
        DB::transaction(function () {
            recordInStream('tenant:3');

            throw new RuntimeException('abort');
        });
    } catch (RuntimeException) {
        //
    }

    expect(registeredStreams())->toBe([])
        ->and(Chronicle::streams())->toBe([]);

    recordInStream('tenant:3');

    expect(registeredStreams())->toBe(['tenant:3'])
        ->and(DB::table('chronicle_entries')->where('stream', 'tenant:3')->count())->toBe(1);
});

it('lists the registered streams, in order, and agrees with the entries', function () {
    foreach (['tenant:2', 'default', 'tenant:10', 'tenant:1'] as $stream) {
        recordInStream($stream);
        recordInStream($stream);
    }

    $fromEntries = DB::table('chronicle_entries')->distinct()->orderBy('stream')->pluck('stream')->all();

    expect(Chronicle::streams())->toBe($fromEntries)
        ->and(Chronicle::streams())->toBe(registeredStreams());
});

it('reads the registry, not the entries, to list streams', function () {
    DB::table('chronicle_streams')->insert(['stream' => 'tenant:listed', 'created_at' => now()]);

    $queries = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $streams = Chronicle::streams();

    expect($streams)->toBe(['tenant:listed'])
        ->and($queries)->toHaveCount(1)
        ->and($queries[0])->toContain('chronicle_streams')
        ->and($queries[0])->not->toContain('chronicle_entries');
});

it('uses the configured name of the registry table', function () {
    Schema::rename('chronicle_streams', 'my_streams');
    config(['chronicle.tables.streams' => 'my_streams']);

    recordInStream('tenant:4');

    expect(DB::table('my_streams')->pluck('stream')->all())->toBe(['tenant:4'])
        ->and(Chronicle::streams())->toBe(['tenant:4']);

    Schema::rename('my_streams', 'chronicle_streams');
});

it('keeps a stream listed after pruning removed all its entries, and skips it when checkpointing', function () {
    recordInStream('tenant:1');
    recordInStream('tenant:2');

    $this->artisan('chronicle:prune', ['--before' => now()->addDay()->toDateString(), '--stream' => 'tenant:1', '--force' => true])->assertExitCode(0);

    expect(DB::table('chronicle_entries')->where('stream', 'tenant:1')->count())->toBe(0)
        ->and(Chronicle::streams())->toBe(['tenant:1', 'tenant:2']);

    $this->artisan('chronicle:checkpoint', ['--all-streams' => true])
        ->expectsOutputToContain('Skipping stream [tenant:1]')
        ->assertExitCode(0);

    expect(DB::table('chronicle_checkpoints')->pluck('stream')->all())->toBe(['tenant:2']);

    $this->artisan('chronicle:verify', ['--all-streams' => true])->assertExitCode(0);

    // Writing to it again simply continues: the registry already knows the name.
    recordInStream('tenant:1');

    expect(DB::table('chronicle_entries')->where('stream', 'tenant:1')->count())->toBe(1)
        ->and(Chronicle::streams())->toBe(['tenant:1', 'tenant:2']);
});

it('appends to a stream that has entries but was never registered', function () {
    // Not registered on PostgreSQL: it adds the row only to a stream that has no
    // entries, so as not to spend a statement on every write. The backfill
    // migration is what registers streams that exist already.
    recordInStream('tenant:1');
    DB::table('chronicle_streams')->delete();

    recordInStream('tenant:1');

    $sequences = DB::table('chronicle_entries')->where('stream', 'tenant:1')->orderBy('sequence')->pluck('sequence')->map(fn ($s) => (int) $s)->all();

    expect($sequences)->toBe([1, 2])
        ->and(registeredStreams())->toBe(DB::connection()->getDriverName() === 'pgsql' ? [] : ['tenant:1']);
});

it('does not read the head of a stream it has just registered', function () {
    if (DB::connection()->getDriverName() === 'pgsql') {
        $this->markTestSkipped('PostgreSQL takes an advisory lock and reads the head, empty or not.');
    }

    $queries = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$queries) {
        $queries[] = strtolower($query->sql);
    });

    recordInStream('tenant:new');

    $headReads = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'order by') && str_contains($sql, 'sequence') && str_contains($sql, 'desc'));

    expect($headReads)->toBe([]);

    $queries = [];

    recordInStream('tenant:new');

    $headReads = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'order by') && str_contains($sql, 'sequence') && str_contains($sql, 'desc'));

    expect($headReads)->toHaveCount(1);
});

it('reads the head of a stream it has registered together with its registry row', function () {
    if (DB::connection()->getDriverName() === 'pgsql') {
        $this->markTestSkipped('PostgreSQL locks with an advisory lock, not the registry row.');
    }

    recordInStream('tenant:known');

    $queries = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$queries) {
        $queries[] = strtolower($query->sql);
    });

    recordInStream('tenant:known');

    $joined = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'join') && str_contains($sql, 'chronicle_streams'));
    $upserts = array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'insert') && str_contains($sql, 'chronicle_streams'));

    expect($joined)->toHaveCount(1)
        ->and($upserts)->toBe([])
        ->and(DB::table('chronicle_entries')->where('stream', 'tenant:known')->pluck('sequence')->map(fn ($s) => (int) $s)->sort()->values()->all())->toBe([1, 2]);
});

it('registers a known stream again when its registry row has gone', function () {
    if (DB::connection()->getDriverName() === 'pgsql') {
        $this->markTestSkipped('PostgreSQL registers a stream only while it has no entries.');
    }

    recordInStream('tenant:known');
    recordInStream('tenant:known');

    DB::table('chronicle_streams')->delete();

    recordInStream('tenant:known');

    expect(registeredStreams())->toBe(['tenant:known'])
        ->and(DB::table('chronicle_entries')->where('stream', 'tenant:known')->orderBy('sequence')->pluck('sequence')->map(fn ($s) => (int) $s)->all())->toBe([1, 2, 3]);
});

it('backfills the registry from the entries and checkpoints that exist', function () {
    foreach (['default', 'tenant:1', 'tenant:2'] as $stream) {
        recordInStream($stream);
    }

    app(CheckpointCreator::class)->create('tenant:2');

    $oldest = DB::table('chronicle_entries')->where('stream', 'tenant:1')->min('created_at');

    registryMigration()->down();

    expect(Schema::hasTable('chronicle_streams'))->toBeFalse();

    registryMigration()->up();

    expect(registeredStreams())->toBe(['default', 'tenant:1', 'tenant:2'])
        ->and(DB::table('chronicle_streams')->where('stream', 'tenant:1')->value('created_at'))->toBe($oldest);
});

it('runs the backfill again without changing a thing', function () {
    recordInStream('tenant:1');
    recordInStream('tenant:2');

    $before = DB::table('chronicle_streams')->orderBy('stream')->get()->all();

    registryMigration()->up();
    registryMigration()->up();

    expect(DB::table('chronicle_streams')->orderBy('stream')->get()->all())->toEqual($before);
});

it('rolls the registry back by dropping the table', function () {
    registryMigration()->down();

    expect(Schema::hasTable('chronicle_streams'))->toBeFalse();

    registryMigration()->up();

    expect(Schema::hasTable('chronicle_streams'))->toBeTrue()
        ->and(Schema::hasColumns('chronicle_streams', ['stream', 'created_at']))->toBeTrue();
});

it('indexes the entries of a stream by date, and builds the index again harmlessly', function () {
    $index = fn (): ?array => collect(Schema::getIndexes('chronicle_entries'))->firstWhere('name', 'chronicle_entries_stream_created_at_index');

    expect($index()['columns'])->toBe(['stream', 'created_at'])
        ->and($index()['unique'])->toBeFalse();

    entryIndexMigration()->up();

    expect($index())->not->toBeNull();

    entryIndexMigration()->down();

    expect($index())->toBeNull();

    entryIndexMigration()->down();
    entryIndexMigration()->up();

    expect($index())->not->toBeNull();
});
