<?php

declare(strict_types=1);

use Chronicle\Anchoring\NullAnchor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

/*
 * The whole of chronicle:doctor on the setups people have.
 */

beforeEach(function () {
    $this->useEloquentDriver();
    $this->travelTo('2026-03-01 12:00:00');
});

/** Two streams with checkpoints, anchors, encryption and a verification that passed. */
function healthyLedger(): void
{
    config([
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => ['null' => ['provider' => NullAnchor::class]],
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.kek.key' => base64_encode(random_bytes(32)),
    ]);

    foreach (['default', 'tenant:1'] as $stream) {
        recordInStream($stream);
    }

    Artisan::call('chronicle:checkpoint --all-streams');
    Artisan::call('chronicle:verify --all-streams --anchors');
    test()->travel(2)->days();
}

it('passes on a healthy ledger with everything on', function () {
    healthyLedger();

    expect(Artisan::call('chronicle:doctor', ['--strict' => true]))->toBe(0)
        ->and(trim(Artisan::output()))->toBe(implode("\n", [
            'Database',
            '  ✓ All tables and columns are there',
            'Signing',
            '  ✓ chronicle-dev-key signs, and its public key accepts the signature',
            'Checkpoints',
            '  ✓ No entry has waited longer than 7 days for a checkpoint',
            'Verification',
            '  ✓ The last verifications passed, and nothing has waited longer than 7 days for one',
            'Anchoring',
            '  ✓ null is loaded, and its latest anchor is stored',
            'Encryption',
            '  ✓ The key works, and opens the stored subject keys',
            '',
            'Everything is fine.',
        ]));
});

it('does not block a first deploy', function () {
    $this->artisan('chronicle:doctor')->expectsOutput('2 warnings.')->assertExitCode(0);
    $this->artisan('chronicle:doctor', ['--strict' => true])->assertExitCode(1);

    Schedule::command('chronicle:checkpoint')->daily();
    Schedule::command('chronicle:verify --resume')->daily();

    $this->artisan('chronicle:doctor', ['--strict' => true])->expectsOutput('Everything is fine.')->assertExitCode(0);
});

it('shows what depends on the database as not checked', function () {
    healthyLedger();
    Schema::drop('chronicle_streams');

    expect(Artisan::call('chronicle:doctor'))->toBe(1);

    $output = Artisan::output();

    expect($output)->toContain('1 failure.')
        ->and(substr_count($output, 'because of the database failure'))->toBe(5);
});

it('writes nothing', function (bool $healthy) {
    healthyLedger();

    if (! $healthy) {
        DB::table('chronicle_entries')->update(['checkpoint_id' => null]);
        DB::table('chronicle_checkpoints')->update(['key_id' => 'gone', 'head_id' => null]);
        DB::table('chronicle_verification_runs')->update(['status' => 'failed']);
        DB::table('chronicle_checkpoint_anchors')->update(['status' => 'failed']);
        config(['chronicle.encryption.kek.key' => base64_encode(random_bytes(32))]);
        $this->travel(30)->days();
    }

    $tables = array_values(config('chronicle.tables'));
    $before = array_map(fn (string $table) => DB::table($table)->get()->toJson(), $tables);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements) {
        $statements[] = strtolower(strtok(ltrim($query->sql, " \n\t("), " \n\t("));
    });

    $exit = Artisan::call('chronicle:doctor');
    $used = array_values(array_unique($statements));

    expect($exit)->toBe($healthy ? 0 : 1)
        ->and($used)->not->toBeEmpty()
        ->and(array_diff($used, ['select', 'pragma', 'show']))->toBe([])
        ->and(array_map(fn (string $table) => DB::table($table)->get()->toJson(), $tables))->toBe($before);
})->with(['healthy' => true, 'broken' => false]);
