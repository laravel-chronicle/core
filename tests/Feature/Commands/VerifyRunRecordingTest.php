<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Facades\Chronicle;
use Chronicle\Verification\VerificationRun;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(fn () => $this->useEloquentDriver());

function recordRunEntries(int $count, string $stream = 'default'): void
{
    foreach (range(1, $count) as $i) {
        Chronicle::stream($stream)->record()->actor(ref('a'))->action("run.$i")->subject(ref('s'))->commit();
    }
}

function tamperRunEntry(int $sequence, string $stream = 'default'): Entry
{
    $entry = Entry::query()->inStream($stream)->where('sequence', $sequence)->firstOrFail();
    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => str_repeat('0', 64)]);

    return $entry;
}

function outcomeMigrationFile(): Migration
{
    /** @var Migration $migration */
    $migration = require __DIR__.'/../../../database/migrations/2026_06_06_000011_add_outcome_to_chronicle_verification_runs.php';

    return $migration;
}

it('records a passed run for every mode', function (array $options, string $mode) {
    recordRunEntries(2);
    $first = app(CheckpointCreator::class)->create();
    recordRunEntries(2);
    $last = app(CheckpointCreator::class)->create();

    $options = array_map(fn ($value) => $value === '@first' ? $first->id : ($value === '@last' ? $last->id : $value), $options);

    $this->artisan('chronicle:verify', $options)->assertSuccessful();

    $run = VerificationRun::query()->sole();

    expect($run->mode)->toBe($mode)
        ->and($run->stream)->toBe('default')
        ->and($run->isPassed())->toBeTrue()
        ->and($run->failure_code)->toBeNull()
        ->and($run->failure_id)->toBeNull()
        ->and($run->failure_sequence)->toBeNull()
        ->and($run->started_at)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->finished_at->gte($run->started_at))->toBeTrue();
})->with([
    'full' => [[], 'full'],
    'since the last checkpoint' => [['--since-last-checkpoint' => true], 'since-last-checkpoint'],
    'from a checkpoint' => [['--from-checkpoint' => '@first'], 'from-checkpoint'],
    'a segment' => [['--from-checkpoint' => '@first', '--to-checkpoint' => '@last'], 'from-checkpoint'],
    'checkpoints only' => [['--checkpoints-only' => true], 'checkpoints-only'],
]);

it('records a passed resume run with the entries it checked', function () {
    recordRunEntries(2);
    app(CheckpointCreator::class)->create();
    $this->artisan('chronicle:verify')->assertSuccessful();
    recordRunEntries(3);
    app(CheckpointCreator::class)->create();

    $this->artisan('chronicle:verify', ['--resume' => true])->assertSuccessful();

    $run = VerificationRun::query()->latestFirst()->firstOrFail();

    expect($run->mode)->toBe('resume')
        ->and($run->verified_count)->toBe(3)
        ->and($run->isPassed())->toBeTrue();
});

it('records a run when the application uses immutable dates', function () {
    Date::use(CarbonImmutable::class);

    try {
        recordRunEntries(2);

        $this->artisan('chronicle:verify')->assertExitCode(0);

        $run = VerificationRun::query()->sole();

        expect($run->isPassed())->toBeTrue()
            ->and($run->started_at)->toBeInstanceOf(CarbonImmutable::class)
            ->and($run->finished_at)->not->toBeNull();
    } finally {
        Date::useDefault();
    }
});

it('records a failed run with its reason and position when the ledger is tampered', function () {
    recordRunEntries(3);
    $tampered = tamperRunEntry(2);

    $this->artisan('chronicle:verify')->assertExitCode(1);

    $run = VerificationRun::query()->sole();

    expect($run->isPassed())->toBeFalse()
        ->and($run->status)->toBe(VerificationRun::STATUS_FAILED)
        ->and($run->mode)->toBe('full')
        ->and($run->stream)->toBe('default')
        ->and($run->failure_code)->toBe('payload_hash_mismatch')
        ->and($run->failure_id)->toBe($tampered->id)
        ->and($run->failure_sequence)->toBe(2)
        ->and($run->last_checkpoint_id)->toBeNull()
        ->and($run->finished_at)->not->toBeNull();
});

it('records a failed run in the incremental modes', function () {
    recordRunEntries(2);
    $first = app(CheckpointCreator::class)->create();
    recordRunEntries(2);
    $tampered = tamperRunEntry(3);
    $last = app(CheckpointCreator::class)->create();

    $this->artisan('chronicle:verify', ['--from-checkpoint' => $first->id, '--to-checkpoint' => $last->id])->assertExitCode(1);
    $this->artisan('chronicle:verify', ['--since-last-checkpoint' => true])->assertSuccessful();

    $failed = VerificationRun::query()->failed()->sole();

    expect($failed->mode)->toBe('from-checkpoint')
        ->and($failed->failure_code)->not->toBeNull()
        ->and($failed->failure_id)->toBe($tampered->id)
        ->and($failed->failure_sequence)->toBe(3);
});

it('records a failed checkpoints-only run with the checkpoint it stopped at', function () {
    recordRunEntries(2);
    $checkpoint = app(CheckpointCreator::class)->create();
    DB::table('chronicle_checkpoints')->where('id', $checkpoint->id)->update(['signature' => base64_encode(str_repeat('x', 64))]);

    $this->artisan('chronicle:verify', ['--checkpoints-only' => true])->assertExitCode(1);

    $run = VerificationRun::query()->failed()->sole();

    expect($run->mode)->toBe('checkpoints-only')
        ->and($run->failure_code)->toBe('checkpoint_signature_invalid')
        ->and($run->failure_id)->toBe($checkpoint->id)
        ->and($run->failure_sequence)->toBeNull();
});

it('does not resume from a failed run', function () {
    recordRunEntries(2);
    $first = app(CheckpointCreator::class)->create();
    $this->artisan('chronicle:verify')->assertSuccessful();

    recordRunEntries(2);
    app(CheckpointCreator::class)->create();
    tamperRunEntry(1);

    // The tamper is in the part a resume from the first checkpoint no longer reads,
    // so only a full run notices it, and it fails.
    $this->artisan('chronicle:verify')->assertExitCode(1);

    $passed = VerificationRun::query()->passed()->sole();

    expect(VerificationRun::query()->failed()->count())->toBe(1);

    // Resume continues from the last PASSED run (the first checkpoint), not from
    // the failed one, which stood at the second.
    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutputToContain('Records checked: 2')
        ->assertSuccessful();

    expect($passed->last_checkpoint_id)->toBe($first->id);
});

it('ignores a failed run that points at a checkpoint, whatever wrote it', function () {
    recordRunEntries(2);
    $first = app(CheckpointCreator::class)->create();
    $this->artisan('chronicle:verify')->assertSuccessful();

    recordRunEntries(2);
    $second = app(CheckpointCreator::class)->create();

    VerificationRun::create([
        'mode' => 'full',
        'stream' => 'default',
        'last_checkpoint_id' => $second->id,
        'verified_count' => 4,
        'status' => VerificationRun::STATUS_FAILED,
    ]);

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutputToContain('Records checked: 2')
        ->assertSuccessful();

    expect(VerificationRun::query()->failed()->count())->toBe(1);
});

it('walks the whole stream on resume when every earlier run failed', function () {
    recordRunEntries(3);
    app(CheckpointCreator::class)->create();
    tamperRunEntry(2);

    $this->artisan('chronicle:verify')->assertExitCode(1);

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('Resume found no previous run; running full verification.')
        ->assertExitCode(1);
});

it('never takes a partial mode run as a resume point', function () {
    recordRunEntries(2);
    app(CheckpointCreator::class)->create();

    $this->artisan('chronicle:verify', ['--since-last-checkpoint' => true])->assertSuccessful();

    expect(VerificationRun::query()->resumable()->exists())->toBeFalse();

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('Resume found no previous run; running full verification.')
        ->assertSuccessful();
});

it('records a run per stream with --all-streams, failures included', function () {
    recordRunEntries(2, 'tenant:1');
    recordRunEntries(2, 'tenant:2');
    recordRunEntries(2, 'tenant:3');
    $tampered = tamperRunEntry(2, 'tenant:2');

    $this->artisan('chronicle:verify', ['--all-streams' => true])
        ->expectsOutputToContain('1 of 3 stream(s) failed verification: tenant:2')
        ->assertExitCode(1);

    expect(VerificationRun::query()->count())->toBe(3)
        ->and(VerificationRun::latestFor('tenant:1')?->isPassed())->toBeTrue()
        ->and(VerificationRun::latestFor('tenant:3')?->isPassed())->toBeTrue();

    $failed = VerificationRun::latestFor('tenant:2');

    expect($failed?->isPassed())->toBeFalse()
        ->and($failed?->failure_id)->toBe($tampered->id)
        ->and($failed?->failure_sequence)->toBe(2);
});

it('keeps the payload out of a failed run', function () {
    recordRunEntries(1);
    tamperRunEntry(1);

    $this->artisan('chronicle:verify')->assertExitCode(1);

    $columns = array_keys(VerificationRun::query()->sole()->getAttributes());

    expect($columns)->not->toContain('payload')
        ->and(json_encode(VerificationRun::query()->sole()->getAttributes()))->not->toContain('run.1');
});

it('reads rows written before failures were recorded as passed', function () {
    outcomeMigrationFile()->down();

    DB::table('chronicle_verification_runs')->insert([
        'id' => (string) Str::ulid(),
        'mode' => 'full',
        'stream' => 'default',
        'verified_count' => 5,
        'status' => 'completed',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    outcomeMigrationFile()->up();

    $run = VerificationRun::query()->sole();

    expect(Schema::hasColumn('chronicle_verification_runs', 'failure_code'))->toBeTrue()
        ->and($run->isPassed())->toBeTrue()
        ->and(VerificationRun::query()->passed()->count())->toBe(1)
        ->and(VerificationRun::query()->failed()->count())->toBe(0)
        ->and(VerificationRun::query()->resumable()->count())->toBe(1)
        ->and($run->started_at)->toBeNull();
});

it('removes its columns on rollback and puts them back', function () {
    outcomeMigrationFile()->down();

    foreach (['started_at', 'finished_at', 'failure_code', 'failure_id', 'failure_sequence'] as $column) {
        expect(Schema::hasColumn('chronicle_verification_runs', $column))->toBeFalse($column);
    }

    outcomeMigrationFile()->up();

    expect(Schema::hasColumn('chronicle_verification_runs', 'failure_sequence'))->toBeTrue();
});

it('answers the last verification of a stream, passed or failed', function () {
    expect(Chronicle::lastVerification())->toBeNull();

    recordRunEntries(2);
    recordRunEntries(1, 'tenant:1');

    $this->artisan('chronicle:verify')->assertSuccessful();
    expect(Chronicle::lastVerification()?->isPassed())->toBeTrue()
        ->and(Chronicle::lastVerification('tenant:1'))->toBeNull();

    tamperRunEntry(1);
    $this->artisan('chronicle:verify')->assertExitCode(1);

    $last = Chronicle::lastVerification('default');

    expect($last?->isPassed())->toBeFalse()
        ->and($last?->failure_code)->toBe('payload_hash_mismatch')
        ->and(VerificationRun::query()->forStream('default')->passed()->count())->toBe(1)
        ->and(VerificationRun::query()->forStream('default')->failed()->count())->toBe(1);

    $this->artisan('chronicle:verify', ['--stream' => 'tenant:1'])->assertSuccessful();
    expect(Chronicle::lastVerification('tenant:1')?->isPassed())->toBeTrue()
        ->and(Chronicle::lastVerification('default')?->isPassed())->toBeFalse();
});

it('rejects an invalid stream name when reading the last verification', function () {
    Chronicle::lastVerification('not valid!');
})->throws(InvalidStreamException::class);
