<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Verification\VerificationRun;
use Illuminate\Support\Facades\DB;

/*
 * A run used to take the latest checkpoint when it ended as its resume point.
 * One created while it was going covers entries the run never read, and the
 * next `--resume` started after them (#308).
 */

beforeEach(fn () => $this->useEloquentDriver());

function resumePointEntry(string $action, string $stream = 'default'): void
{
    Chronicle::stream($stream)->record()->actor(ref('a'))->action($action)->subject(ref('s'))->commit();
}

/**
 * Append an entry and checkpoint it, as another process would, once the next
 * walk has read its entries. The walk has pinned its head by then.
 */
function checkpointDuringNextWalk(string $action): void
{
    $done = false;

    DB::listen(function ($query) use (&$done, $action) {
        if ($done || preg_match('/^select \* from .chronicle_entries. where .*order by .sequence. asc/', $query->sql) !== 1) {
            return;
        }

        $done = true;
        resumePointEntry($action);
        app(CheckpointCreator::class)->create();
    });
}

function tamperResumePointEntry(string $action): Entry
{
    $entry = Entry::query()->where('action', $action)->sole();
    DB::table('chronicle_entries')->where('id', $entry->id)->update(['payload_hash' => str_repeat('0', 64)]);

    return $entry;
}

it('resumes over the entries checkpointed while a full run was going', function () {
    resumePointEntry('entry.before');
    $before = app(CheckpointCreator::class)->create();

    checkpointDuringNextWalk('entry.during');
    $this->artisan('chronicle:verify')
        ->expectsOutputToContain('Entries checked: 1')
        ->assertSuccessful();

    expect(Checkpoint::query()->count())->toBe(2)
        ->and(VerificationRun::query()->sole()->last_checkpoint_id)->toBe($before->id);

    $late = tamperResumePointEntry('entry.during');

    $this->artisan('chronicle:verify', ['--resume' => true])->assertExitCode(1);

    expect(Chronicle::lastVerification()?->failure_id)->toBe($late->id)
        ->and(Chronicle::lastVerification()?->last_checkpoint_id)->toBeNull();
});

it('resumes over the entries checkpointed while a resumed run was going', function () {
    resumePointEntry('entry.first');
    app(CheckpointCreator::class)->create();
    $this->artisan('chronicle:verify')->assertSuccessful();

    resumePointEntry('entry.before');
    $before = app(CheckpointCreator::class)->create();

    checkpointDuringNextWalk('entry.during');
    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutputToContain('Records checked: 1')
        ->assertSuccessful();

    expect(Checkpoint::query()->count())->toBe(3)
        ->and(Chronicle::lastVerification()?->mode)->toBe('resume')
        ->and(Chronicle::lastVerification()?->last_checkpoint_id)->toBe($before->id);

    $late = tamperResumePointEntry('entry.during');

    $this->artisan('chronicle:verify', ['--resume' => true])->assertExitCode(1);

    expect(Chronicle::lastVerification()?->failure_id)->toBe($late->id);
});

it('has no resume point when the first checkpoint came while the run was going', function () {
    resumePointEntry('entry.before');

    checkpointDuringNextWalk('entry.during');
    $this->artisan('chronicle:verify')->assertSuccessful();

    expect(Checkpoint::query()->count())->toBe(1)
        ->and(VerificationRun::query()->sole()->last_checkpoint_id)->toBeNull();

    tamperResumePointEntry('entry.during');

    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutput('Resume found no previous run; running full verification.')
        ->assertExitCode(1);
});

it('records the checkpoint of each stream with --all-streams', function () {
    $checkpoints = [];

    foreach (['tenant:1', 'tenant:2'] as $stream) {
        resumePointEntry('entry.before', $stream);
        $checkpoints[$stream] = app(CheckpointCreator::class)->create($stream)->id;
    }

    $this->artisan('chronicle:verify', ['--all-streams' => true])->assertSuccessful();

    foreach ($checkpoints as $stream => $id) {
        expect(VerificationRun::latestFor($stream)?->last_checkpoint_id)->toBe($id);
    }
});
