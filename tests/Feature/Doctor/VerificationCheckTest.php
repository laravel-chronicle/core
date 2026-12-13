<?php

declare(strict_types=1);

use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Lifecycle\LegalHold;
use Chronicle\Verification\VerificationRun;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->useEloquentDriver();
    $this->travelTo('2026-03-01 12:00:00');
});

/** Break the payload hash of the first entry of a stream, and give it back. */
function breakFirstEntry(string $stream = 'default'): string
{
    $entry = Entry::query()->inStream($stream)->orderBy('sequence')->firstOrFail();
    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => str_repeat('0', 64)]);

    return $entry->payload_hash;
}

it('passes after a verification that passed', function () {
    recordInStream('default');
    recordInStream('tenant:1');
    Artisan::call('chronicle:verify --all-streams');
    $this->travel(7)->days();

    expect(doctorResults('Verification'))->toBe(['ok: The last verifications passed, and nothing has waited longer than 7 days for one']);
});

it('warns about a last verification that failed', function () {
    recordInStream('default');
    breakFirstEntry();
    Artisan::call('chronicle:verify');
    $this->travel(1)->days();

    expect(doctorResults('Verification'))->toBe(['warning: The default stream failed verification on 2026-03-01: payload_hash_mismatch'])
        ->and(doctorFixes('Verification'))->toBe(['Run php artisan chronicle:verify --resume and look into what it reports.']);
});

it('warns about a failure until the whole stream passed again', function () {
    recordInStream('tenant:1');
    app(CheckpointCreator::class)->create('tenant:1');
    $hash = breakFirstEntry('tenant:1');
    Artisan::call('chronicle:verify --stream=tenant:1');
    $this->travel(1)->hours();

    // It passes: it starts after the broken entry.
    expect(Artisan::call('chronicle:verify --stream=tenant:1 --since-last-checkpoint'))->toBe(0)
        ->and(doctorResults('Verification')[0])->toStartWith('warning: The tenant:1 stream failed verification')
        ->and(doctorFixes('Verification'))->toBe(['Run php artisan chronicle:verify --resume --stream=tenant:1 and look into what it reports.']);

    DB::table('chronicle_entries')->update(['payload_hash' => $hash]);
    Artisan::call('chronicle:verify --stream=tenant:1 --resume');

    expect(doctorResults('Verification')[0])->toStartWith('ok: ');
});

it('warns about a last verification that is too old', function () {
    recordInStream('default');
    recordInStream('tenant:1');
    Artisan::call('chronicle:verify --all-streams');
    $this->travel(5)->days();
    Artisan::call('chronicle:verify');
    $this->travel(5)->days();

    expect(doctorResults('Verification'))->toBe(['warning: The last verification of the tenant:1 stream was 10 days ago'])
        ->and(doctorFixes('Verification'))->toBe(['Schedule chronicle:verify --all-streams, or check that the scheduler runs.'])
        ->and(doctorResults('Verification', 30)[0])->toStartWith('ok: ');
});

it('warns about old entries that were never verified, also with a schedule', function () {
    Schedule::command('chronicle:verify')->daily();
    recordInStream('default');
    recordInStream('tenant:1');
    $this->travel(8)->days();
    Artisan::call('chronicle:verify');

    expect(doctorResults('Verification'))->toBe(['warning: The tenant:1 stream was never verified']);
});

it('gives no warning about new entries that were never verified', function () {
    recordInStream('default');
    Artisan::call('chronicle:verify');
    recordInStream('tenant:1');
    $this->travel(2)->days();

    expect(doctorResults('Verification')[0])->toStartWith('ok: ');
});

it('looks at the schedule while nothing was verified', function (bool $entries) {
    if ($entries) {
        recordInStream('default');
    }

    expect(doctorResults('Verification'))->toBe(['warning: Nothing was verified yet, and chronicle:verify is not in the schedule'])
        ->and(doctorFixes('Verification'))->toBe(['Schedule it, for example daily, unless you run it in another way.']);

    Schedule::command('chronicle:verify-export storage/export')->daily();

    expect(doctorResults('Verification')[0])->toStartWith('warning: ');

    Schedule::command('chronicle:verify --resume')->daily();

    expect(doctorResults('Verification'))->toBe(['ok: Nothing was verified yet, and chronicle:verify is in the schedule']);
})->with(['no entries' => false, 'new entries' => true]);

it('names the streams with a failure first and counts the rest', function () {
    foreach (range(1, 7) as $i) {
        recordInStream("tenant:$i");
    }

    Artisan::call('chronicle:verify --all-streams');
    $this->travel(10)->days();
    breakFirstEntry('tenant:7');
    Artisan::call('chronicle:verify --stream=tenant:7');

    $results = doctorResults('Verification');

    expect($results)->toHaveCount(6)
        ->and($results[0])->toStartWith('warning: The tenant:7 stream failed verification')
        ->and($results[1])->toBe('warning: The last verification of the tenant:1 stream was 10 days ago')
        ->and($results[5])->toBe('warning: 2 more streams have a failed, old or missing verification')
        ->and(doctorFixes('Verification')[5])->toBe('Run php artisan chronicle:verify --all-streams --resume.');
});

it('gives fixes that work on a pruned ledger', function (string $stream, string $option) {
    LegalHold::place('stdClass', 'held');

    foreach (['held', 's', 's'] as $subject) {
        recordInStream($stream, subject: $subject);
    }

    app(CheckpointCreator::class)->create($stream);
    recordInStream($stream);
    Artisan::call("chronicle:verify --stream=$stream");
    DB::table('chronicle_entries')->where('sequence', 2)->delete();
    $this->travel(9)->days();

    // A plain run in the schedule would fail every day.
    expect(doctorFixes('Verification'))->toBe(["Schedule chronicle:verify$option --resume, or check that the scheduler runs."]);

    DB::table('chronicle_verification_runs')->delete();

    expect(doctorFixes('Verification'))->toBe(["Schedule chronicle:verify$option --resume, or check that the scheduler runs."]);
})->with([['default', ''], ['tenant:1', ' --all-streams']]);

it('is satisfied after the fix for many streams, also when they were pruned', function () {
    // Three entries each: with only the oldest entry left, nothing the chain
    // binds would be left to verify.
    foreach (range(1, 7) as $i) {
        recordInStream("tenant:$i");
        recordInStream("tenant:$i");
        app(CheckpointCreator::class)->create("tenant:$i");
        recordInStream("tenant:$i");
    }

    DB::table('chronicle_entries')->where('sequence', 1)->delete();
    Artisan::call('chronicle:verify --all-streams');

    expect(doctorResults('Verification'))->toHaveCount(6)
        ->and(Artisan::call('chronicle:verify --all-streams --resume'))->toBe(0)
        ->and(doctorResults('Verification')[0])->toStartWith('ok: ');
});

it('does not ask for a schedule when all entries were pruned', function () {
    recordInStream('default');
    Artisan::call('chronicle:verify');
    DB::table('chronicle_entries')->delete();

    expect(doctorResults('Verification'))->toBe(['ok: No entries are left to verify']);
});

it('reads a run from before 1.18', function () {
    recordInStream('default');
    VerificationRun::create(['mode' => 'full', 'stream' => 'default', 'verified_count' => 1, 'status' => VerificationRun::STATUS_PASSED]);

    expect(doctorResults('Verification')[0])->toStartWith('ok: ');

    $this->travel(9)->days();

    expect(doctorResults('Verification'))->toBe(['warning: The last verification of the default stream was 9 days ago']);
});

it('is not checked when the database check failed', function () {
    Schema::drop('chronicle_legal_holds');

    expect(doctorResults('Verification'))->toBe(['skipped: Not checked, because of the database failure']);
});
