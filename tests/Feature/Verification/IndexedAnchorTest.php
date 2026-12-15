<?php

declare(strict_types=1);

/*
 * Providers that keep their own record of anchors outside the database, such
 * as S3 Object Lock (laravel-chronicle/anchor-s3), are checked from that
 * record, not from the anchor rows:
 *
 * - GHSA-r6xh-rq3p-q94f: an anchor row set to failed or pending, or deleted,
 *   skipped its provider. The record is checked by checkpoint id instead.
 * - GHSA-r247-2phq-4cgj, for these providers: a deleted checkpoint left its
 *   anchor behind, unchecked. An anchor without a checkpoint now fails.
 */

use Chronicle\Anchoring\CheckpointAnchor;
use Chronicle\Anchoring\CheckpointAnchorer;
use Chronicle\Anchoring\CheckpointDigest;
use Chronicle\Anchoring\NullAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Facades\Chronicle;
use Chronicle\Tests\Fakes\RecordingAnchor;
use Chronicle\Verification\AnchorVerifier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->useEloquentDriver();
    RecordingAnchor::reset();
    config([
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => [
            'recording' => ['provider' => RecordingAnchor::class],
            'null' => ['provider' => NullAnchor::class],
        ],
    ]);
    // Anchored explicitly below.
    Queue::fake();
});

/**
 * @param  list<string>  $providers
 */
function indexedCheckpoint(int $n, array $providers = ['recording', 'null']): Checkpoint
{
    Chronicle::record()->actor(ref('a'))->action("a.$n")->subject(ref('s'))->commit();
    $checkpoint = app(CheckpointCreator::class)->create();

    foreach ($providers as $provider) {
        app(CheckpointAnchorer::class)->anchor($checkpoint, $provider);
    }

    return $checkpoint;
}

/**
 * Rewrite the checkpoint, as with a valid signing key, and the NullAnchor row
 * with it: that one lives in the database.
 */
function indexedRewrite(Checkpoint $checkpoint): Checkpoint
{
    DB::table('chronicle_checkpoints')->where('id', $checkpoint->id)->update(['chain_hash' => str_repeat('b', 64)]);
    $rewritten = Checkpoint::query()->findOrFail($checkpoint->id);
    $digest = CheckpointDigest::for($rewritten);
    CheckpointAnchor::query()->where('checkpoint_id', $checkpoint->id)->where('provider', 'null')->update(['proof' => $digest, 'reference' => $digest]);

    return $rewritten;
}

it('passes --anchors when the record holds every checkpoint', function () {
    indexedCheckpoint(1);
    indexedCheckpoint(2);

    $this->artisan('chronicle:verify', ['--checkpoints-only' => true, '--anchors' => true])->assertSuccessful();
});

it('fails a rewritten checkpoint from the record, whatever its anchor row says', function (Closure $row) {
    $checkpoint = indexedCheckpoint(1);
    $rewritten = indexedRewrite($checkpoint);
    $row(CheckpointAnchor::query()->where('checkpoint_id', $checkpoint->id)->where('provider', 'recording'));

    $verifier = app(AnchorVerifier::class);

    expect($verifier->checkpointHasValidAnchor($rewritten))->toBeFalse();
})->with([
    'anchored' => [fn ($row) => null],
    'set to failed' => [fn ($row) => $row->update(['status' => 'failed'])],
    'set to pending' => [fn ($row) => $row->update(['status' => 'pending'])],
    'deleted' => [fn ($row) => $row->delete()],
    'pointing elsewhere' => [fn ($row) => $row->update(['reference' => 'x', 'proof' => 'y'])],
]);

it('names the provider whose record fails the checkpoint', function () {
    $rewritten = indexedRewrite(indexedCheckpoint(1));

    $result = app(AnchorVerifier::class)->verify(new Collection([$rewritten]));

    expect($result->failureType())->toBe('anchor_invalid')
        ->and($result->anchorFailure()?->provider)->toBe('recording');
});

it('fails when the record can not be read for a checkpoint', function () {
    indexedCheckpoint(1, ['null']);
    RecordingAnchor::$unreadable = true;

    $this->artisan('chronicle:verify', ['--checkpoints-only' => true, '--anchors' => true])
        ->expectsOutputToContain('Type: anchor_invalid')
        ->assertFailed();
});

it('passes a checkpoint the record never anchored, on its other anchors', function () {
    // Anchoring to it failed, for example while S3 was down. A locked object
    // can't be removed, so its absence is real.
    indexedCheckpoint(1, ['null']);

    $this->artisan('chronicle:verify', ['--checkpoints-only' => true, '--anchors' => true])->assertSuccessful();
});

it('ignores the anchor rows of a provider with a record', function () {
    // The record decides: a row claiming an anchor the record doesn't hold
    // neither passes nor fails the checkpoint.
    $checkpoint = indexedCheckpoint(1, ['null']);
    CheckpointAnchor::query()->create([
        'id' => (string) Str::ulid(),
        'checkpoint_id' => $checkpoint->id,
        'provider' => 'recording',
        'status' => 'anchored',
        'reference' => 'elsewhere',
        'created_at' => now(),
    ]);

    expect(app(AnchorVerifier::class)->checkpointHasValidAnchor($checkpoint))->toBeTrue();
});

it('fails a checkpoint with no anchor at all', function () {
    indexedCheckpoint(1, []);

    $this->artisan('chronicle:verify', ['--checkpoints-only' => true, '--anchors' => true])->assertFailed();
});

it('passes a checkpoint anchored only in the record, without a row', function () {
    $checkpoint = indexedCheckpoint(1, ['recording']);
    CheckpointAnchor::query()->where('checkpoint_id', $checkpoint->id)->delete();

    expect(app(AnchorVerifier::class)->checkpointHasValidAnchor($checkpoint))->toBeTrue();
});

it('fails an anchor in the record whose checkpoint is gone', function (array $options) {
    indexedCheckpoint(1);
    $gone = indexedCheckpoint(2);
    indexedCheckpoint(3);
    Checkpoint::query()->whereKey($gone->id)->delete();

    $this->artisan('chronicle:verify', $options + ['--anchors' => true])
        ->expectsOutputToContain('Type: anchor_without_checkpoint')
        ->expectsOutputToContain("Checkpoint: $gone->id")
        ->assertFailed();
})->with([
    // --checkpoints-only fails first, on the broken checkpoint chain.
    'the full walk' => [[]],
    'since the last checkpoint' => [['--since-last-checkpoint' => true]],
]);

it('fails when the newest checkpoint is deleted', function () {
    // GHSA-r247: deleting the newest checkpoints left no trace for verify.
    indexedCheckpoint(1);
    $newest = indexedCheckpoint(2);
    Checkpoint::query()->whereKey($newest->id)->delete();

    $this->artisan('chronicle:verify', ['--anchors' => true])
        ->expectsOutputToContain("Checkpoint: $newest->id")
        ->assertFailed();
});

it('passes an anchor whose checkpoint is listed in missing_checkpoints', function () {
    // After a database restore, for example: config is outside the database.
    indexedCheckpoint(1);
    $gone = indexedCheckpoint(2);
    Checkpoint::query()->whereKey($gone->id)->delete();
    config(['chronicle.anchoring.providers.recording.missing_checkpoints' => [$gone->id]]);

    $this->artisan('chronicle:verify', ['--checkpoints-only' => true, '--anchors' => true])->assertSuccessful();
});

it('counts a checkpoint of another stream as present', function () {
    indexedCheckpoint(1);
    Chronicle::stream('billing')->record()->actor(ref('a'))->action('b.1')->subject(ref('s'))->commit();
    $other = app(CheckpointCreator::class)->create('billing');
    app(CheckpointAnchorer::class)->anchor($other, 'recording');

    $this->artisan('chronicle:verify', ['--checkpoints-only' => true, '--anchors' => true])->assertSuccessful();
});

it('fails closed when the record can not be listed', function () {
    indexedCheckpoint(1, ['null']);
    RecordingAnchor::$unlistable = true;

    $this->artisan('chronicle:verify', ['--checkpoints-only' => true, '--anchors' => true])
        ->expectsOutputToContain('Type: anchor_index_unreadable')
        ->expectsOutputToContain('Provider: recording')
        ->doesntExpectOutputToContain('Checkpoint:')
        ->assertFailed();
});

it('lists the record once per verification', function () {
    indexedCheckpoint(1);
    indexedCheckpoint(2);

    $this->artisan('chronicle:verify', ['--checkpoints-only' => true, '--anchors' => true])->assertSuccessful();

    expect(RecordingAnchor::$listings)->toBe(1);
});
