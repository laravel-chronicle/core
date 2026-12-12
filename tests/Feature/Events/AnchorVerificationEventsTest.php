<?php

declare(strict_types=1);

use Chronicle\Anchoring\AnchorManager;
use Chronicle\Anchoring\CheckpointAnchorer;
use Chronicle\Anchoring\NullAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Events\AnchorVerificationFailed;
use Chronicle\Events\AnchorVerificationPassed;
use Chronicle\Tests\Fakes\FlakyAnchor;
use Chronicle\Tests\Fakes\RefusingAnchorVerifier;
use Chronicle\Verification\AnchorFailure;
use Chronicle\Verification\AnchorVerifier;
use Chronicle\Verification\VerificationEvents;
use Chronicle\Verification\VerificationResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->useEloquentDriver();
    config([
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => ['null' => ['provider' => NullAnchor::class]],
    ]);
    // Anchoring is driven explicitly, so a checkpoint can be left without one.
    Queue::fake();
});

function anchoredCheckpoint(string $stream = 'default', bool $anchored = true): Checkpoint
{
    recordInStream($stream);
    $checkpoint = app(CheckpointCreator::class)->create($stream);

    if ($anchored) {
        app(CheckpointAnchorer::class)->anchor($checkpoint, 'null');
    }

    return $checkpoint;
}

function breakAnchorOf(Checkpoint $checkpoint): void
{
    DB::table('chronicle_checkpoint_anchors')->where('checkpoint_id', $checkpoint->id)->update(['proof' => str_repeat('0', 64)]);
}

function verifyAnchorsOf(Checkpoint ...$checkpoints): void
{
    app(AnchorVerifier::class)->verify(new Collection($checkpoints));
}

/**
 * The anchor events fired while $verify ran.
 *
 * @return list<AnchorVerificationPassed|AnchorVerificationFailed>
 */
function anchorEventsOf(Closure $verify): array
{
    Event::fake([AnchorVerificationPassed::class, AnchorVerificationFailed::class]);

    $verify();

    return [
        ...Event::dispatched(AnchorVerificationPassed::class)->map(fn (array $args) => $args[0])->values()->all(),
        ...Event::dispatched(AnchorVerificationFailed::class)->map(fn (array $args) => $args[0])->values()->all(),
    ];
}

it('fires when anchors pass', function (array $streams, ?string $stream) {
    $checkpoints = array_map(fn (string $name) => anchoredCheckpoint($name), $streams);

    $events = anchorEventsOf(fn () => verifyAnchorsOf(...$checkpoints));

    expect($events)->toEqual([new AnchorVerificationPassed(checked: count($streams), stream: $stream)])
        ->and(unserialize(serialize($events)))->toEqual($events);
})->with([
    'one stream' => [['tenant:1', 'tenant:1'], 'tenant:1'],
    'several streams' => [['default', 'tenant:1'], null],
    'none' => [[], null],
]);

it('says which anchor is bad', function () {
    $good = anchoredCheckpoint('tenant:1');
    $bad = anchoredCheckpoint('tenant:1');
    breakAnchorOf($bad);

    $events = anchorEventsOf(fn () => verifyAnchorsOf($good, $bad));

    expect($events)->toEqual([
        new AnchorVerificationFailed(
            failureCode: 'anchor_invalid',
            failures: [new AnchorFailure(checkpointId: $bad->id, provider: 'null', stream: 'tenant:1')],
        ),
    ])->and(unserialize(serialize($events)))->toEqual($events);
});

it('has no provider when a checkpoint has no anchor', function () {
    $checkpoint = anchoredCheckpoint(anchored: false);

    expect(anchorEventsOf(fn () => verifyAnchorsOf($checkpoint)))->toEqual([
        new AnchorVerificationFailed(
            failureCode: 'anchor_invalid',
            failures: [new AnchorFailure(checkpointId: $checkpoint->id, provider: null, stream: 'default')],
        ),
    ]);
});

it('fires nothing for a single checkpoint check', function () {
    $good = anchoredCheckpoint();
    $bad = anchoredCheckpoint(anchored: false);

    expect(anchorEventsOf(function () use ($good, $bad) {
        expect(app(AnchorVerifier::class)->checkpointHasValidAnchor($good))->toBeTrue()
            ->and(app(AnchorVerifier::class)->checkpointHasValidAnchor($bad))->toBeFalse();
    }))->toBe([]);
});

it('fires nothing for anchors verified without events', function () {
    $bad = anchoredCheckpoint(anchored: false);

    expect(anchorEventsOf(function () use ($bad) {
        $result = app(AnchorVerifier::class)->withoutEvents()->verify(new Collection([$bad]));

        expect($result->hasFailed())->toBeTrue()
            ->and($result->failureType())->toBe('anchor_invalid')
            ->and($result->entryId())->toBe($bad->id);
    }))->toBe([]);
});

it('asks an extended verifier about each checkpoint', function () {
    $checkpoint = anchoredCheckpoint();

    $verifier = new RefusingAnchorVerifier(app(AnchorManager::class));

    expect($verifier->withoutEvents()->verify(new Collection([$checkpoint]))->hasFailed())->toBeTrue()
        ->and(anchorEventsOf(fn () => $verifier->verify(new Collection([$checkpoint]))))->toEqual([
            new AnchorVerificationFailed(
                failureCode: 'anchor_invalid',
                failures: [new AnchorFailure(checkpointId: $checkpoint->id, provider: null, stream: 'default')],
            ),
        ]);
});

it('names the checkpoint when an extended verifier made the result itself', function () {
    $checkpoint = anchoredCheckpoint('tenant:1');

    $result = new VerificationResult;
    $result->fail('anchor_invalid', $checkpoint->id);

    expect(VerificationEvents::forAnchors($result, new Collection([$checkpoint])))->toEqual(new AnchorVerificationFailed(
        failureCode: 'anchor_invalid',
        failures: [new AnchorFailure(checkpointId: $checkpoint->id, provider: null, stream: 'tenant:1')],
    ));
});

it('asks a provider once, and names it whatever it would say the next time', function () {
    $checkpoint = anchoredCheckpoint();
    FlakyAnchor::$asked = 0;
    config(['chronicle.anchoring.providers' => ['null' => ['provider' => FlakyAnchor::class]]]);
    app()->forgetInstance(AnchorManager::class);

    $events = anchorEventsOf(fn () => app(AnchorVerifier::class)->verify(new Collection([$checkpoint])));

    expect(FlakyAnchor::$asked)->toBe(1)
        ->and($events)->toEqual([
            new AnchorVerificationFailed(
                failureCode: 'anchor_invalid',
                failures: [new AnchorFailure(checkpointId: $checkpoint->id, provider: 'null', stream: 'default')],
            ),
        ]);
});

it('returns the result of an anchor check when a listener throws', function () {
    Exceptions::fake();
    Event::listen(fn (AnchorVerificationPassed $event) => throw new RuntimeException('webhook down'));

    expect(app(AnchorVerifier::class)->verify(new Collection([anchoredCheckpoint()]))->isValid())->toBeTrue();

    Exceptions::assertReported(RuntimeException::class);
});

it('fires one event for chronicle:anchor:verify when every anchor passes', function () {
    anchoredCheckpoint();
    anchoredCheckpoint();
    anchoredCheckpoint();

    $events = anchorEventsOf(fn () => $this->artisan('chronicle:anchor:verify')->assertExitCode(0)->run());

    expect($events)->toEqual([new AnchorVerificationPassed(checked: 3, stream: 'default')]);
});

it('fires one event for chronicle:anchor:verify with every failed anchor', function () {
    $first = anchoredCheckpoint();
    $good = anchoredCheckpoint();
    $last = anchoredCheckpoint('tenant:1');
    breakAnchorOf($first);
    breakAnchorOf($last);

    $events = anchorEventsOf(fn () => $this->artisan('chronicle:anchor:verify')->assertExitCode(1)->run());

    expect($events)->toHaveCount(1)
        ->and($events[0]->failureCode)->toBe('anchor_invalid')
        ->and($events[0]->failures)->toEqualCanonicalizing([
            new AnchorFailure(checkpointId: $first->id, provider: 'null', stream: 'default'),
            new AnchorFailure(checkpointId: $last->id, provider: 'null', stream: 'tenant:1'),
        ]);
});

it('lists an anchor whose checkpoint is gone', function () {
    $checkpoint = anchoredCheckpoint();

    // The foreign key deletes the anchors with their checkpoint, so hide the
    // row instead: a ledger restored without its constraints has no such key.
    $scopes = Checkpoint::getAllGlobalScopes();
    Checkpoint::addGlobalScope('gone', fn (Builder $query) => $query->whereRaw('1 = 0'));

    try {
        $events = anchorEventsOf(fn () => $this->artisan('chronicle:anchor:verify')->assertExitCode(1)->run());
    } finally {
        Checkpoint::setAllGlobalScopes($scopes);
    }

    expect($events)->toEqual([
        new AnchorVerificationFailed(
            failureCode: 'anchor_invalid',
            failures: [new AnchorFailure(checkpointId: $checkpoint->id, provider: 'null', stream: null)],
        ),
    ]);
});

it('fires nothing when there are no anchors to verify', function () {
    anchoredCheckpoint(anchored: false);

    expect(anchorEventsOf(fn () => $this->artisan('chronicle:anchor:verify')->assertExitCode(1)->run()))->toBe([]);
});

it('keeps the exit code of chronicle:anchor:verify when a listener throws', function () {
    Exceptions::fake();
    Event::listen([AnchorVerificationPassed::class, AnchorVerificationFailed::class], fn () => throw new RuntimeException('webhook down'));
    $checkpoint = anchoredCheckpoint();

    $this->artisan('chronicle:anchor:verify')->assertExitCode(0);
    breakAnchorOf($checkpoint);
    $this->artisan('chronicle:anchor:verify')->assertExitCode(1);

    Exceptions::assertReportedCount(2);
});
