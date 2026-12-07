<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Entry\Entry;
use Chronicle\Exports\ExportManager;
use Chronicle\Facades\Chronicle;
use Chronicle\Verification\CheckpointChainVerifier;
use Chronicle\Verification\EntryVerifier;
use Chronicle\Verification\ExportVerifier;
use Chronicle\Verification\IntegrityVerifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/*
 * tests/Fixtures/legacy-ledger holds a ledger written by Chronicle 1.17, before
 * streams existed: six entries and two signed checkpoints as stored rows, and the
 * export the same code produced. The tests put those rows into the pre-stream
 * schema, run the streams migration, and check that nothing was re-hashed.
 */

function streamsMigration(): Migration
{
    /** @var Migration $migration */
    $migration = require __DIR__.'/../../../database/migrations/2026_06_06_000008_add_stream_to_chronicle_tables.php';

    return $migration;
}

/**
 * @return array{entries: list<array<string, mixed>>, checkpoints: list<array<string, mixed>>}
 */
function legacyFixture(): array
{
    $dir = __DIR__.'/../../Fixtures/legacy-ledger';

    return [
        'entries' => json_decode((string) file_get_contents($dir.'/entries.json'), true, 512, JSON_THROW_ON_ERROR),
        'checkpoints' => json_decode((string) file_get_contents($dir.'/checkpoints.json'), true, 512, JSON_THROW_ON_ERROR),
    ];
}

/**
 * Put the database back to the pre-stream schema and load the legacy rows.
 */
function loadLegacyLedger(): void
{
    dropEntryDateIndex();
    streamsMigration()->down();

    expect(Schema::hasColumn('chronicle_entries', 'stream'))->toBeFalse();

    $fixture = legacyFixture();

    DB::table('chronicle_checkpoints')->insert($fixture['checkpoints']);
    DB::table('chronicle_entries')->insert($fixture['entries']);
}

it('upgrades a ledger written before streams without re-hashing a thing', function () {
    loadLegacyLedger();

    $before = DB::table('chronicle_entries')->orderBy('sequence')->get(['id', 'payload_hash', 'chain_hash', 'sequence'])->all();

    streamsMigration()->up();

    $after = DB::table('chronicle_entries')->orderBy('sequence')->get(['id', 'payload_hash', 'chain_hash', 'sequence'])->all();

    expect($after)->toEqual($before)
        ->and(DB::table('chronicle_entries')->distinct()->pluck('stream')->all())->toBe(['default'])
        ->and(DB::table('chronicle_checkpoints')->distinct()->pluck('stream')->all())->toBe(['default']);
});

it('verifies the upgraded ledger as the default stream, checkpoints included', function () {
    loadLegacyLedger();
    streamsMigration()->up();

    $result = app(IntegrityVerifier::class)->verify();

    expect($result->isValid())->toBeTrue()
        ->and($result->checked())->toBe(6)
        ->and(app(IntegrityVerifier::class)->forStream('default')->verify()->checked())->toBe(6)
        ->and(app(CheckpointChainVerifier::class)->verify()->isValid())->toBeTrue()
        ->and(app(CheckpointChainVerifier::class)->verify()->checked())->toBe(2);

    foreach (Entry::query()->orderBy('sequence')->get() as $entry) {
        expect(app(EntryVerifier::class)->verify($entry->id)->isValid())->toBeTrue();
    }

    $last = Checkpoint::query()->orderBy('entry_count')->get()->last();

    expect(app(IntegrityVerifier::class)->verifyFrom($last)->isValid())->toBeTrue()
        ->and(app(IntegrityVerifier::class)->verifyEntryRange(2, 5)->isValid())->toBeTrue();
});

it('verifies an export written before streams', function () {
    $result = app(ExportVerifier::class)->verify(__DIR__.'/../../Fixtures/legacy-ledger/export');

    expect($result->isValid())->toBeTrue()
        ->and($result->entryCount())->toBe(6)
        ->and($result->stream())->toBe('default');
});

it('verifies the same export before and after the upgrade', function () {
    loadLegacyLedger();
    streamsMigration()->up();

    // A fresh export of the upgraded ledger holds the very same entries.
    $path = storage_path('chronicle-test-upgrade-export-'.uniqid());

    $this->useEloquentDriver();
    app(ExportManager::class)->export($path);

    $legacy = (string) file_get_contents(__DIR__.'/../../Fixtures/legacy-ledger/export/entries.ndjson');
    $now = (string) file_get_contents($path.'/entries.ndjson');

    $ids = fn (string $ndjson): array => array_map(
        fn (string $line): array => [json_decode($line, true)['id'], json_decode($line, true)['chain_hash']],
        array_values(array_filter(explode("\n", $ndjson))),
    );

    expect(app(ExportVerifier::class)->verify($path)->isValid())->toBeTrue()
        ->and($ids($now))->toBe($ids($legacy));

    File::deleteDirectory($path);
});

it('keeps appending to the old chain after the upgrade', function () {
    loadLegacyLedger();
    streamsMigration()->up();

    $this->useEloquentDriver();

    $head = Entry::query()->where('sequence', 6)->firstOrFail();

    Chronicle::record()->actor('system')->action('after.upgrade')->subject(ref('ledger'))->commit();

    $next = Entry::query()->where('sequence', 7)->firstOrFail();

    expect($next->stream)->toBe('default')
        ->and($next->chain_hash)->toBe(hash('sha256', $head->chain_hash.$next->payload_hash))
        ->and(app(IntegrityVerifier::class)->verify()->checked())->toBe(7)
        ->and(app(IntegrityVerifier::class)->verify()->isValid())->toBeTrue();
});

it('lets streams start next to an upgraded ledger, each from sequence 1', function () {
    loadLegacyLedger();
    streamsMigration()->up();

    $this->useEloquentDriver();

    recordInStream('tenant:1');
    recordInStream('tenant:1');

    expect(Entry::query()->inStream('tenant:1')->pluck('sequence')->map(fn ($s) => (int) $s)->all())->toBe([1, 2])
        ->and(app(IntegrityVerifier::class)->forStream('tenant:1')->verify()->isValid())->toBeTrue()
        ->and(app(IntegrityVerifier::class)->verify()->isValid())->toBeTrue();
});

it('is safe to run twice', function () {
    loadLegacyLedger();

    streamsMigration()->up();
    streamsMigration()->up();

    expect(app(IntegrityVerifier::class)->verify()->isValid())->toBeTrue();
});

it('was written by code that did not know streams: the fixture has no stream anywhere', function () {
    $fixture = legacyFixture();

    expect(array_keys($fixture['entries'][0]))->not->toContain('stream')
        ->and(array_keys($fixture['checkpoints'][0]))->not->toContain('stream')
        ->and($fixture['entries'][0]['chain_hash'])->toBe(hash('sha256', '0'.$fixture['entries'][0]['payload_hash']));
});
