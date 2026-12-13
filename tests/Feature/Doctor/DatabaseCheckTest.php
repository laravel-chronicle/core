<?php

declare(strict_types=1);

use Chronicle\Doctor\LedgerSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The migrations are rolled back with the config as the test left it.
beforeEach(fn () => $this->chronicleConfig = ['chronicle.connection' => config('chronicle.connection'), 'chronicle.tables' => config('chronicle.tables')]);
afterEach(fn () => config($this->chronicleConfig));

it('knows every column the migrations make', function () {
    expect(array_keys(LedgerSchema::TABLES))->toEqualCanonicalizing(array_keys(config('chronicle.tables')));

    foreach (LedgerSchema::TABLES as $key => $columns) {
        expect($columns)->toEqualCanonicalizing(Schema::getColumnListing(config("chronicle.tables.$key")));
    }
});

it('passes on a migrated database', function () {
    expect(doctorResults('Database'))->toBe(['ok: All tables and columns are there']);
});

it('names the tables and columns that are missing', function () {
    Schema::drop('chronicle_streams');
    Schema::table('chronicle_verification_runs', fn (Blueprint $table) => $table->dropColumn(['started_at', 'finished_at']));

    expect(doctorResults('Database'))
        ->toBe(['failure: Missing: columns started_at, finished_at of chronicle_verification_runs; table chronicle_streams'])
        ->and(doctorFixes('Database'))->toBe(['Run php artisan chronicle:install --migrate. If the tables exist elsewhere, check CHRONICLE_DB_CONNECTION and chronicle.tables.']);
});

it('names one missing column', function () {
    Schema::table('chronicle_legal_holds', fn (Blueprint $table) => $table->dropColumn('reason'));

    expect(doctorResults('Database'))->toBe(['failure: Missing: column reason of chronicle_legal_holds']);
});

it('looks for the tables under their configured names', function () {
    config(['chronicle.tables.entries' => 'audit_entries']);

    expect(doctorResults('Database'))->toBe(['failure: Missing: table audit_entries']);

    Schema::rename('chronicle_entries', 'audit_entries');

    try {
        expect(doctorResults('Database'))->toBe(['ok: All tables and columns are there']);
    } finally {
        Schema::rename('audit_entries', 'chronicle_entries');
    }
});

it('looks on the configured connection', function () {
    config([
        'database.connections.audit' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'chronicle.connection' => 'audit',
    ]);

    expect(doctorResults('Database')[0])->toStartWith('failure: Missing: table chronicle_entries; table chronicle_checkpoints; ');
});

it('reports a database it cannot read', function () {
    config([
        'database.connections.audit' => ['driver' => 'sqlite', 'database' => '/no/such/audit.sqlite', 'prefix' => ''],
        'chronicle.connection' => 'audit',
    ]);

    expect(doctorResults('Database'))->toHaveCount(1)
        ->and(doctorResults('Database')[0])->toStartWith("failure: The database can't be read: ")->not->toContain('select')
        ->and(doctorFixes('Database'))->toBe(['Check CHRONICLE_DB_CONNECTION and that connection in config/database.php.'])
        ->and(app(LedgerSchema::class)->isComplete())->toBeFalse();
});
