<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => $this->useEloquentDriver());

/**
 * Build a 1.10-shaped checkpoint: signed head chain_hash, but no range columns
 * and no checkpoint_id stamped on entries (simulating the pre-1.11 gap).
 */
function seedLegacyCheckpoint(): Checkpoint
{
    // Create a 1.11 checkpoint, then strip the range data + coverage to emulate
    // a pre-1.11 (1.10-shaped) row.
    $checkpoint = app(CheckpointCreator::class)->create();

    DB::table('chronicle_checkpoints')->where('id', $checkpoint->id)->update([
        'head_id' => null,
        'entry_count' => null,
        'previous_checkpoint_id' => null,
    ]);
    DB::table('chronicle_entries')->update(['checkpoint_id' => null]);

    return Checkpoint::findOrFail($checkpoint->id);
}

it('backfills range columns and checkpoint_id for a legacy checkpoint', function () {
    foreach (range(1, 3) as $i) {
        Chronicle::record()->actor(ref('a'))->action("a.$i")->subject(ref('s'))->commit();
    }
    $legacy = seedLegacyCheckpoint();
    $head = Entry::query()->orderByDesc('sequence')->firstOrFail();

    $this->artisan('chronicle:checkpoints:backfill')->assertSuccessful();

    $legacy->refresh();

    expect($legacy->head_id)->toBe($head->id)
        ->and($legacy->entry_count)->toBe(3)
        ->and($legacy->previous_checkpoint_id)->toBeNull()
        ->and(Entry::query()->whereNull('checkpoint_id')->count())->toBe(0);
});

it('is idempotent on re-run', function () {
    foreach (range(1, 3) as $i) {
        Chronicle::record()->actor(ref('a'))->action("a.$i")->subject(ref('s'))->commit();
    }
    seedLegacyCheckpoint();

    $this->artisan('chronicle:checkpoints:backfill')->assertSuccessful();
    $first = Checkpoint::query()->firstOrFail()->only(['head_id', 'entry_count']);

    $this->artisan('chronicle:checkpoints:backfill')->assertSuccessful();
    $second = Checkpoint::query()->firstOrFail()->only(['head_id', 'entry_count']);

    expect($second)->toBe($first);
});

it('writes nothing in dry-run mode', function () {
    foreach (range(1, 3) as $i) {
        Chronicle::record()->actor(ref('a'))->action("a.$i")->subject(ref('s'))->commit();
    }
    $legacy = seedLegacyCheckpoint();

    $this->artisan('chronicle:checkpoints:backfill', ['--dry-run' => true])
        ->assertSuccessful();

    $legacy->refresh();

    expect($legacy->head_id)->toBeNull()
        ->and(Entry::query()->whereNull('checkpoint_id')->count())->toBe(3);
});

/**
 * Two streams with checkpoints that overlap in sequence and time, and a third
 * with no checkpoint.
 */
function seedStreamsWithCheckpoints(): void
{
    $creator = app(CheckpointCreator::class);

    foreach (['default', 'default', 'tenant:1', 'tenant:1', 'tenant:1', 'tenant:2'] as $stream) {
        recordInStream($stream);
    }

    $creator->create('default');
    test()->travel(1)->minutes();
    $creator->create('tenant:1');
    test()->travel(1)->minutes();

    foreach (['default', 'tenant:1', 'tenant:1'] as $stream) {
        recordInStream($stream);
    }

    $creator->create('default');
    test()->travel(1)->minutes();
    $creator->create('tenant:1');
    recordInStream('default');
}

/**
 * Everything the backfill can write.
 *
 * @return array{checkpoints: array<string, array<string, mixed>>, entries: array<string, string|null>}
 */
function backfilledState(): array
{
    return [
        'checkpoints' => Checkpoint::query()->orderBy('id')->get()
            ->mapWithKeys(fn (Checkpoint $checkpoint) => [$checkpoint->id => $checkpoint->only(['head_id', 'entry_count', 'previous_checkpoint_id'])])
            ->all(),
        'entries' => Entry::query()->orderBy('id')->pluck('checkpoint_id', 'id')->all(),
    ];
}

it('leaves checkpoints of several streams that need nothing as they are', function () {
    seedStreamsWithCheckpoints();
    $before = backfilledState();

    $this->artisan('chronicle:checkpoints:backfill')
        ->expectsOutputToContain('0 checkpoint(s) updated, 0 entry(ies) stamped')
        ->assertSuccessful();

    expect(backfilledState())->toBe($before);

    $this->artisan('chronicle:verify', ['--all-streams' => true])->assertSuccessful();
    $this->artisan('chronicle:verify', ['--all-streams' => true, '--checkpoints-only' => true])->assertSuccessful();
});

it('backfills each stream as its own chain', function () {
    seedStreamsWithCheckpoints();
    $before = backfilledState();

    DB::table('chronicle_checkpoints')->update(['head_id' => null, 'entry_count' => null, 'previous_checkpoint_id' => null]);
    DB::table('chronicle_entries')->update(['checkpoint_id' => null]);

    $this->artisan('chronicle:checkpoints:backfill')
        ->expectsOutputToContain('4 checkpoint(s) updated, 8 entry(ies) stamped')
        ->assertSuccessful();

    expect(backfilledState())->toBe($before);
});

it('counts only what needs a backfill in dry-run mode with several streams', function () {
    seedStreamsWithCheckpoints();

    $this->artisan('chronicle:checkpoints:backfill', ['--dry-run' => true])
        ->expectsOutputToContain('0 checkpoint(s) updated, 0 entry(ies) stamped')
        ->assertSuccessful();
});
