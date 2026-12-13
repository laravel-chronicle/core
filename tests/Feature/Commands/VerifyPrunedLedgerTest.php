<?php

declare(strict_types=1);

use Chronicle\Anchoring\CheckpointAnchorer;
use Chronicle\Anchoring\NullAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Facades\Chronicle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * A checkpoint's entry_count used to count the rows still in the table, so it
 * dropped after a prune, and chronicle:verify took the highest one for the
 * last checkpoint (#324).
 */

beforeEach(function () {
    $this->useEloquentDriver();
    config([
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => ['null' => ['provider' => NullAnchor::class]],
    ]);
    // Anchoring is driven explicitly.
    Queue::fake();
});

/**
 * Entries and an anchored checkpoint over them, then 40 days go by.
 */
function prunedLedgerRound(int $entries): Checkpoint
{
    foreach (range(1, $entries) as $ignored) {
        recordInStream('default');
    }

    $checkpoint = app(CheckpointCreator::class)->create();
    app(CheckpointAnchorer::class)->anchor($checkpoint, 'null');

    test()->travel(40)->days();

    return $checkpoint;
}

function pruneOldEntries(): void
{
    test()->artisan('chronicle:prune', ['--older-than' => 50, '--force' => true])->assertSuccessful();
}

/**
 * Four checkpoints, the counts of the last two as they were stored before the
 * fix, with the entries of the first one pruned.
 *
 * @return list<Checkpoint>
 */
function ledgerWithDroppedCounts(): array
{
    $checkpoints = array_map(prunedLedgerRound(...), [10, 3, 2, 1]);

    Chronicle::newEntryQuery()->where('checkpoint_id', $checkpoints[0]->id)->toBase()->delete();
    DB::table('chronicle_checkpoints')->where('id', $checkpoints[2]->id)->update(['entry_count' => 5]);
    DB::table('chronicle_checkpoints')->where('id', $checkpoints[3]->id)->update(['entry_count' => 6]);

    return $checkpoints;
}

it('keeps the entry count of new checkpoints growing after a prune', function () {
    $counts = [];

    foreach ([10, 3, 2, 2] as $entries) {
        $counts[] = prunedLedgerRound($entries)->entry_count;
        pruneOldEntries();
    }

    expect($counts)->toBe([10, 13, 15, 17])
        ->and(Chronicle::newEntryQuery()->count())->toBeLessThan(17);
});

it('verifies a ledger that is pruned regularly since its last checkpoint', function () {
    foreach ([10, 3, 2, 2] as $entries) {
        prunedLedgerRound($entries);
        pruneOldEntries();
        recordInStream('default');

        $this->artisan('chronicle:verify', ['--since-last-checkpoint' => true])
            ->expectsOutputToContain('Records checked: 1')
            ->assertSuccessful();
    }
});

it('starts from the newest checkpoint when counts dropped before the fix', function () {
    ledgerWithDroppedCounts();
    recordInStream('default');

    $this->artisan('chronicle:verify', ['--since-last-checkpoint' => true])
        ->expectsOutputToContain('Records checked: 1')
        ->assertSuccessful();
});

it('records the newest checkpoint as the point to resume from', function () {
    $checkpoints = array_map(prunedLedgerRound(...), [4, 2]);
    DB::table('chronicle_checkpoints')->where('id', $checkpoints[1]->id)->update(['entry_count' => 1]);

    $this->artisan('chronicle:verify')->assertSuccessful();

    expect(Chronicle::lastVerification()?->last_checkpoint_id)->toBe($checkpoints[1]->id);
});

it('checks the anchors of checkpoints whose count dropped', function (array $options, int $unanchored) {
    $checkpoints = ledgerWithDroppedCounts();
    $options = array_map(fn ($value) => is_int($value) ? $checkpoints[$value]->id : $value, $options);

    $this->artisan('chronicle:verify', $options + ['--anchors' => true])->assertSuccessful();

    DB::table('chronicle_checkpoint_anchors')->where('checkpoint_id', $checkpoints[$unanchored]->id)->delete();

    $this->artisan('chronicle:verify', $options + ['--anchors' => true])
        ->expectsOutput('Anchor verification failed.')
        ->expectsOutput('Checkpoint: '.$checkpoints[$unanchored]->id)
        ->assertExitCode(1);
})->with([
    'since the last checkpoint' => [['--since-last-checkpoint' => true], 3],
    'from a checkpoint, the newest' => [['--from-checkpoint' => 1], 3],
    'from a checkpoint, one in between' => [['--from-checkpoint' => 1], 2],
    'a segment' => [['--from-checkpoint' => 1, '--to-checkpoint' => 2], 2],
]);

it('leaves the anchors outside a segment alone when counts dropped', function () {
    $checkpoints = ledgerWithDroppedCounts();
    DB::table('chronicle_checkpoint_anchors')->whereIn('checkpoint_id', [$checkpoints[0]->id, $checkpoints[3]->id])->delete();

    $this->artisan('chronicle:verify', [
        '--from-checkpoint' => $checkpoints[1]->id,
        '--to-checkpoint' => $checkpoints[2]->id,
        '--anchors' => true,
    ])->expectsOutputToContain('Anchors verified: 2')->assertSuccessful();
});

it('checks the anchors of checkpoints whose count dropped on a resume', function () {
    $checkpoints = array_map(prunedLedgerRound(...), [10, 3]);
    $this->artisan('chronicle:verify')->assertSuccessful();
    $checkpoints[] = prunedLedgerRound(2);
    DB::table('chronicle_checkpoints')->where('id', $checkpoints[2]->id)->update(['entry_count' => 5]);
    DB::table('chronicle_checkpoint_anchors')->where('checkpoint_id', $checkpoints[2]->id)->delete();

    $this->artisan('chronicle:verify', ['--resume' => true, '--anchors' => true])
        ->expectsOutput('Anchor verification failed.')
        ->expectsOutput('Checkpoint: '.$checkpoints[2]->id)
        ->assertExitCode(1);

    app(CheckpointAnchorer::class)->anchor($checkpoints[2], 'null');

    // The owed check starts at the checkpoint the failed one stopped at.
    $this->artisan('chronicle:verify', ['--resume' => true])
        ->expectsOutputToContain('Anchors verified: 1')
        ->assertSuccessful();
});

it('does not lower the count of checkpoints when it backfills a pruned ledger', function () {
    $checkpoints = array_map(prunedLedgerRound(...), [10, 3, 2]);
    Chronicle::newEntryQuery()->where('checkpoint_id', $checkpoints[0]->id)->toBase()->delete();

    $this->artisan('chronicle:checkpoints:backfill')
        ->expectsOutputToContain('0 checkpoint(s) updated, 0 entry(ies) stamped')
        ->assertSuccessful();

    expect(Checkpoint::query()->orderBy('created_at')->pluck('entry_count')->all())->toBe([10, 13, 15]);
});

it('repairs counts that dropped when it backfills', function () {
    ledgerWithDroppedCounts();

    $this->artisan('chronicle:checkpoints:backfill')
        ->expectsOutputToContain('2 checkpoint(s) updated, 0 entry(ies) stamped')
        ->assertSuccessful();

    expect(Checkpoint::query()->orderBy('created_at')->pluck('entry_count')->all())->toBe([10, 13, 15, 16]);
});
