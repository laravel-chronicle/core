<?php

declare(strict_types=1);

use Chronicle\Anchoring\CheckpointAnchor;
use Chronicle\Anchoring\CheckpointAnchorer;
use Chronicle\Anchoring\NullAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Contracts\AnchorProvider;
use Chronicle\Tests\Fakes\UntouchedAnchor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->useEloquentDriver();
    $this->travelTo('2026-03-01 12:00:00');
    useAnchorProviders(['null' => ['provider' => NullAnchor::class]]);
    Queue::fake();
});

/** @param array<string, mixed> $providers */
function useAnchorProviders(array $providers): void
{
    config(['chronicle.anchoring.enabled' => true, 'chronicle.anchoring.providers' => $providers]);
}

/** A checkpoint with an anchor in this status, or none. */
function doctorAnchoredCheckpoint(?string $status = 'anchored', string $stream = 'default'): Checkpoint
{
    recordInStream($stream);
    $checkpoint = app(CheckpointCreator::class)->create($stream);

    if ($status !== null) {
        app(CheckpointAnchorer::class)->anchor($checkpoint, 'null')->update(['status' => $status]);
    }

    return $checkpoint;
}

it('is off when anchoring is off', function () {
    config(['chronicle.anchoring.enabled' => false]);

    expect(doctorResults('Anchoring'))->toBe(['skipped: Off']);
});

it('passes when the latest anchor is stored', function () {
    doctorAnchoredCheckpoint();

    expect(doctorResults('Anchoring'))->toBe(['ok: null is loaded, and its latest anchor is stored']);
});

it('passes when nothing is anchored yet', function () {
    expect(doctorResults('Anchoring'))->toBe(['ok: null is loaded, nothing is anchored yet']);
});

it('reports that there is no provider', function () {
    useAnchorProviders([]);

    expect(doctorResults('Anchoring'))->toBe(['failure: Anchoring is on, but chronicle.anchoring.providers is empty'])
        ->and(doctorFixes('Anchoring'))->toBe(['Add a provider, or set CHRONICLE_ANCHORING_ENABLED=false.']);
});

it('checks every provider when one cannot be loaded', function () {
    useAnchorProviders(['gone' => ['provider' => 'App\\Gone'], 'null' => ['provider' => NullAnchor::class]]);

    expect(doctorResults('Anchoring'))->toBe([
        "failure: The provider gone can't be loaded: Chronicle anchor provider [gone] must implement ".AnchorProvider::class.'.',
        'ok: null is loaded, nothing is anchored yet',
    ])->and(doctorFixes('Anchoring')[0])->toBe('Check its entry in chronicle.anchoring.providers.');
});

it('reports that the latest anchor failed', function () {
    doctorAnchoredCheckpoint('failed');
    $this->travel(1)->minutes();
    doctorAnchoredCheckpoint('failed');

    expect(doctorResults('Anchoring'))->toBe(['failure: The latest anchor of null failed'])
        ->and(doctorFixes('Anchoring'))->toBe(['Run php artisan chronicle:anchor:retry. It prints the reason.']);

    $this->artisan('chronicle:anchor:retry')->assertSuccessful();

    expect(doctorResults('Anchoring')[0])->toStartWith('ok: ');
});

it('warns about older anchors that failed', function () {
    doctorAnchoredCheckpoint('failed');
    $this->travel(1)->minutes();
    doctorAnchoredCheckpoint();

    expect(doctorResults('Anchoring'))->toBe(['warning: 1 older anchor of null failed'])
        ->and(doctorFixes('Anchoring'))->toBe(['Run php artisan chronicle:anchor:retry. It prints the reason.']);
});

it('warns about anchors that have been pending for over an hour', function () {
    doctorAnchoredCheckpoint('pending');
    doctorAnchoredCheckpoint('pending');
    $this->travel(60)->minutes();

    expect(doctorResults('Anchoring'))->toBe(['ok: null is loaded, and its latest anchor is pending']);

    $this->travel(1)->minutes();

    expect(doctorResults('Anchoring'))->toBe(['warning: 2 anchors of null have been pending for over an hour'])
        ->and(doctorFixes('Anchoring'))->toBe(['Run php artisan chronicle:anchor:retry --status=pending.']);

    $this->artisan('chronicle:anchor:retry', ['--status' => 'pending'])->assertSuccessful();

    expect(doctorResults('Anchoring')[0])->toStartWith('ok: ');
});

it('warns when anchors are no longer made, until the fix it gives', function (string $stream, string $option) {
    doctorAnchoredCheckpoint(stream: $stream);
    $this->travel(1)->days();
    doctorAnchoredCheckpoint(null, $stream);
    $this->travel(30)->minutes();

    expect(doctorResults('Anchoring')[0])->toStartWith('ok: ');

    $this->travel(31)->minutes();

    expect(doctorResults('Anchoring'))->toBe(['warning: The newest checkpoint over an hour old of the '.$stream.' stream has no null anchor'])
        ->and(doctorFixes('Anchoring'))->toBe([
            "Check that a queue worker runs for the anchoring queue, then run php artisan chronicle:checkpoint --anchor$option.",
        ]);

    $this->artisan("chronicle:checkpoint --anchor$option")->assertSuccessful();

    expect(doctorResults('Anchoring')[0])->toStartWith('ok: ')
        ->and(Checkpoint::query()->count())->toBe(2);
})->with([['default', ''], ['tenant:1', ' --stream=tenant:1']]);

it('notices it also when there is a new checkpoint every few minutes', function () {
    doctorAnchoredCheckpoint();

    foreach (range(1, 8) as $ignored) {
        $this->travel(10)->minutes();
        doctorAnchoredCheckpoint(null);
    }

    expect(doctorResults('Anchoring')[0])->toStartWith('warning: The newest checkpoint over an hour old');
});

it('warns when nothing was ever anchored', function () {
    doctorAnchoredCheckpoint(null);
    $this->travel(59)->minutes();

    expect(doctorResults('Anchoring'))->toBe(['ok: null is loaded, nothing is anchored yet']);

    $this->travel(2)->minutes();

    expect(doctorResults('Anchoring'))->toBe(['warning: The newest checkpoint over an hour old of the default stream has no null anchor']);

    $this->artisan('chronicle:checkpoint --anchor')->assertSuccessful();

    expect(doctorResults('Anchoring'))->toBe(['ok: null is loaded, and its latest anchor is stored']);
});

it('looks at every stream', function () {
    foreach (range(1, 7) as $i) {
        doctorAnchoredCheckpoint(null, "tenant:$i");
    }

    $this->travel(2)->hours();
    doctorAnchoredCheckpoint();

    expect(doctorResults('Anchoring'))->toBe([
        'warning: The newest checkpoints over an hour old of 7 streams have no null anchor: tenant:1, tenant:2, tenant:3, tenant:4, tenant:5 and 2 more',
    ])->and(doctorFixes('Anchoring'))->toBe([
        'Check that a queue worker runs for the anchoring queue, then run php artisan chronicle:checkpoint --anchor --all-streams.',
    ]);

    $this->artisan('chronicle:checkpoint --anchor --all-streams')->assertSuccessful();

    expect(doctorResults('Anchoring')[0])->toStartWith('ok: ');
});

it('leaves out a stream whose entries were all pruned', function () {
    doctorAnchoredCheckpoint(null);
    DB::table('chronicle_entries')->delete();
    $this->travel(2)->hours();

    expect(doctorResults('Anchoring')[0])->toStartWith('ok: ');
});

it('does not count the anchors of another provider', function () {
    doctorAnchoredCheckpoint('failed');
    CheckpointAnchor::query()->update(['provider' => 'removed']);

    expect(doctorResults('Anchoring'))->toBe(['ok: null is loaded, nothing is anchored yet']);
});

it('makes no anchor and verifies none', function () {
    doctorAnchoredCheckpoint();
    CheckpointAnchor::query()->update(['provider' => 'untouched']);
    useAnchorProviders(['untouched' => ['provider' => UntouchedAnchor::class]]);
    UntouchedAnchor::$calls = 0;

    expect(doctorResults('Anchoring')[0])->toStartWith('ok: ')
        ->and(UntouchedAnchor::$calls)->toBe(0)
        ->and(CheckpointAnchor::query()->count())->toBe(1);
});

it('leaves the stored anchors out when the database check failed', function () {
    useAnchorProviders(['null' => ['provider' => NullAnchor::class], 'gone' => ['provider' => 'App\\Gone']]);
    Schema::drop('chronicle_legal_holds');

    expect(doctorResults('Anchoring'))->toHaveCount(2)
        ->and(doctorResults('Anchoring')[0])->toBe('skipped: null is loaded. Its anchors: not checked, because of the database failure')
        ->and(doctorResults('Anchoring')[1])->toStartWith('failure: ');
});
