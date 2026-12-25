<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Console\Commands\CreateCheckpointCommand;
use Chronicle\Facades\Chronicle;
use Chronicle\Lifecycle\LegalHold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->useEloquentDriver();
    $this->travelTo('2026-03-01 12:00:00');
});

/** @param list<string> $subjects */
function checkpointedEntries(array $subjects = ['s'], string $stream = 'default'): Checkpoint
{
    foreach ($subjects as $subject) {
        recordInStream($stream, subject: $subject);
    }

    return app(CheckpointCreator::class)->create($stream);
}

it('passes when no entry has waited too long', function () {
    checkpointedEntries();
    $this->travel(30)->days();
    recordInStream('default');
    $this->travel(6)->days();

    expect(doctorResults('Checkpoints'))->toBe(['ok: No entry has waited longer than 7 days for a checkpoint']);
});

it('warns about entries that have waited for a checkpoint', function () {
    checkpointedEntries(['s', 's', 's']);
    recordInStream('default');
    recordInStream('default');
    $this->travel(12)->days();
    recordInStream('default');

    expect(doctorResults('Checkpoints'))->toBe(['warning: 3 entries of the default stream have waited for a checkpoint for 12 days'])
        ->and(doctorFixes('Checkpoints'))->toBe(['Schedule chronicle:checkpoint, or check that the scheduler runs.']);
});

it('warns when there never was a checkpoint', function () {
    recordInStream('default');
    $this->travel(8)->days();

    expect(doctorResults('Checkpoints'))->toBe(['warning: 1 entry of the default stream has waited for a checkpoint for 8 days']);
});

it('gives no warning at exactly the max age, and one a second later', function () {
    recordInStream('default');
    $this->travel(7)->days();

    expect(doctorResults('Checkpoints')[0])->toStartWith('ok: ');

    $this->travel(1)->seconds();

    expect(doctorResults('Checkpoints')[0])->toBe('warning: 1 entry of the default stream has waited for a checkpoint for 7 days');
});

it('takes another max age', function () {
    recordInStream('default');
    $this->travel(20)->days();

    expect(doctorResults('Checkpoints', 30))->toBe(['ok: No entry has waited longer than 30 days for a checkpoint'])
        ->and(doctorResults('Checkpoints', 1)[0])->toStartWith('warning: ');

    $this->travel(-19)->days();

    expect(doctorResults('Checkpoints', 1))->toBe(['ok: No entry has waited longer than 1 day for a checkpoint']);
});

it('names a stream that waits, and only that one', function () {
    checkpointedEntries();
    checkpointedEntries(stream: 'tenant:1');
    recordInStream('tenant:2');
    $this->travel(9)->days();

    expect(doctorResults('Checkpoints'))->toBe(['warning: 1 entry of the tenant:2 stream has waited for a checkpoint for 9 days'])
        ->and(doctorFixes('Checkpoints'))->toBe(['Schedule chronicle:checkpoint --all-streams, or check that the scheduler runs.']);
});

it('names the five streams that waited longest and counts the rest', function () {
    foreach (range(1, 8) as $i) {
        recordInStream("tenant:$i");
        $this->travel(1)->days();
    }

    $this->travel(20)->days();
    $results = doctorResults('Checkpoints');

    expect($results)->toHaveCount(6)
        ->and($results[0])->toBe('warning: 1 entry of the tenant:1 stream has waited for a checkpoint for 28 days')
        ->and($results[4])->toContain('tenant:5')
        ->and($results[5])->toBe('warning: Entries of 3 more streams have waited longer than 7 days');
});

it('warns without entries when the checkpoint command is not in the schedule', function () {
    expect(doctorResults('Checkpoints'))->toBe(['warning: No entries yet, and chronicle:checkpoint is not in the schedule'])
        ->and(doctorFixes('Checkpoints'))->toBe(['Schedule it, for example daily, unless you run it in another way.']);
});

it('finds the command in the schedule', function (string $command) {
    Schedule::command($command)->daily();

    expect(doctorResults('Checkpoints'))->toBe(['ok: No entries yet, and chronicle:checkpoint is in the schedule']);
})->with(['chronicle:checkpoint', 'chronicle:checkpoint --all-streams', CreateCheckpointCommand::class]);

it('does not take another command or a closure for the checkpoint command', function () {
    Schedule::command('chronicle:checkpoints:backfill')->daily();
    Schedule::command('my:chronicle:checkpoint')->daily();
    Schedule::call(fn () => null)->daily();

    expect(doctorResults('Checkpoints')[0])->toEndWith('is not in the schedule');
});

it('does not ask for a schedule once there are entries', function () {
    checkpointedEntries();

    expect(doctorResults('Checkpoints')[0])->toStartWith('ok: ');
});

it('warns about checkpoints that are not backfilled, until they are', function () {
    checkpointedEntries();
    checkpointedEntries();
    DB::table('chronicle_checkpoints')->update(['head_id' => null, 'entry_count' => null, 'previous_checkpoint_id' => null]);
    DB::table('chronicle_entries')->update(['checkpoint_id' => null]);
    $this->travel(30)->days();

    // The entries the backfill has yet to stamp are not said to wait.
    expect(doctorResults('Checkpoints'))->toBe(['warning: 2 checkpoints from before 1.11 are not backfilled'])
        ->and(doctorFixes('Checkpoints'))->toBe(['Run php artisan chronicle:checkpoints:backfill.']);

    $this->artisan('chronicle:checkpoints:backfill')->assertSuccessful();

    expect(doctorResults('Checkpoints')[0])->toStartWith('ok: ');
});

it('also tells which entries wait when there are checkpoints to backfill', function () {
    checkpointedEntries();
    DB::table('chronicle_checkpoints')->update(['head_id' => null]);
    DB::table('chronicle_entries')->update(['checkpoint_id' => null]);
    recordInStream('default');
    $this->travel(30)->days();

    expect(doctorResults('Checkpoints'))->toBe([
        'warning: 1 checkpoint from before 1.11 is not backfilled',
        'warning: 1 entry of the default stream has waited for a checkpoint for 30 days',
    ]);
});

it('does not ask for a schedule when all entries were pruned', function () {
    checkpointedEntries();
    DB::table('chronicle_entries')->delete();

    expect(doctorResults('Checkpoints'))->toBe(['ok: No entries are left that need a checkpoint']);
});

it('does not ask to backfill a checkpoint whose last entry was pruned', function () {
    $pruned = checkpointedEntries();
    checkpointedEntries();
    DB::table('chronicle_checkpoints')->where('id', $pruned->id)->update(['head_id' => null, 'entry_count' => null]);
    DB::table('chronicle_entries')->where('checkpoint_id', $pruned->id)->delete();

    expect(doctorResults('Checkpoints')[0])->toStartWith('ok: ');
});

it('finds nothing wrong with a ledger that was pruned', function (int $keptDays) {
    LegalHold::place('stdClass', 'held');
    checkpointedEntries(['held', 's', 'held', 's']);
    $this->travel(40)->days();
    checkpointedEntries(['s', 's']);
    $this->travel(2)->days();
    $this->artisan('chronicle:prune', ['--older-than' => $keptDays, '--force' => true])->assertSuccessful();

    expect(Chronicle::newEntryQuery()->count())->toBe($keptDays === 1 ? 2 : 4)
        ->and(doctorResults('Checkpoints')[0])->toStartWith('ok: ');
})->with(['the old ones' => 30, 'all but the held ones' => 1]);

it('leaves out a stream whose entries were all pruned', function () {
    recordInStream('tenant:1');
    checkpointedEntries();
    DB::table('chronicle_entries')->where('stream', 'tenant:1')->delete();
    $this->travel(30)->days();

    expect(doctorResults('Checkpoints')[0])->toStartWith('ok: ');
});

it('is not checked when the database check failed', function () {
    Schema::drop('chronicle_legal_holds');

    expect(doctorResults('Checkpoints'))->toBe(['skipped: Not checked, because of the database failure']);
});
