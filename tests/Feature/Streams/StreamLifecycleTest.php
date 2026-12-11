<?php

declare(strict_types=1);

use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Lifecycle\LegalHold;
use Chronicle\Verification\IntegrityVerifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->useEloquentDriver();
});

function pruneEverythingBefore(): string
{
    return now()->addDay()->toDateString();
}

it('prunes one stream and leaves the others whole', function () {
    recordInStream('tenant:1', 'a.one');
    recordInStream('tenant:1', 'a.two');
    recordInStream('tenant:2', 'b.one');
    recordInStream('default', 'd.one');

    $this->artisan('chronicle:prune', ['--before' => pruneEverythingBefore(), '--stream' => 'tenant:1'])->assertExitCode(0);

    expect(Entry::query()->inStream('tenant:1')->count())->toBe(0)
        ->and(Entry::query()->inStream('tenant:2')->count())->toBe(1)
        ->and(Entry::query()->inStream('default')->count())->toBe(1);
});

it('prunes every stream when none is named', function () {
    recordInStream('tenant:1');
    recordInStream('tenant:2');
    recordInStream('default');

    $this->artisan('chronicle:prune', ['--before' => pruneEverythingBefore()])->assertExitCode(0);

    expect(Entry::query()->count())->toBe(0);
});

it('previews the prune of one stream', function () {
    recordInStream('tenant:1');
    recordInStream('tenant:2');

    $this->artisan('chronicle:prune', ['--before' => pruneEverythingBefore(), '--stream' => 'tenant:2', '--dry-run' => true])
        ->expectsOutputToContain('Would prune 1 entries')
        ->assertExitCode(0);

    expect(Entry::query()->count())->toBe(2);
});

it('refuses to prune a stream\'s anchored entries, and not another stream\'s', function () {
    recordInStream('tenant:1');
    recordInStream('tenant:2');

    app(CheckpointCreator::class)->create('tenant:1');

    $this->artisan('chronicle:prune', ['--before' => pruneEverythingBefore(), '--stream' => 'tenant:1'])
        ->expectsOutputToContain('anchored by a checkpoint')
        ->assertExitCode(1);

    $this->artisan('chronicle:prune', ['--before' => pruneEverythingBefore(), '--stream' => 'tenant:2'])->assertExitCode(0);

    expect(Entry::query()->inStream('tenant:1')->count())->toBe(1)
        ->and(Entry::query()->inStream('tenant:2')->count())->toBe(0);
});

it('keeps a pruned stream verifiable from its checkpoint', function () {
    recordInStream('tenant:1', 'a.one');
    recordInStream('tenant:1', 'a.two');
    $checkpoint = app(CheckpointCreator::class)->create('tenant:1');
    recordInStream('tenant:1', 'a.three');
    recordInStream('tenant:2', 'b.one');

    DB::table('chronicle_entries')->whereIn('action', ['a.one', 'a.two', 'b.one'])->update(['created_at' => now()->subDays(10)]);

    $this->artisan('chronicle:prune', ['--older-than' => 5, '--stream' => 'tenant:1', '--force' => true])->assertExitCode(0);

    $verifier = app(IntegrityVerifier::class);

    expect(Entry::query()->inStream('tenant:1')->pluck('action')->all())->toBe(['a.three'])
        ->and(Entry::query()->inStream('tenant:2')->count())->toBe(1)
        ->and($verifier->forStream('tenant:1')->verifyFrom($checkpoint)->isValid())->toBeTrue()
        ->and($verifier->forStream('tenant:1')->verifyFrom($checkpoint)->checked())->toBe(1)
        ->and($verifier->forStream('tenant:2')->verify()->isValid())->toBeTrue();
});

it('refuses an invalid stream name when pruning', function () {
    $this->artisan('chronicle:prune', ['--before' => pruneEverythingBefore(), '--stream' => 'bad name'])
        ->expectsOutputToContain('not valid')
        ->assertExitCode(1);
});

it('holds a subject in one stream only: pruning spares that stream and takes the others', function () {
    recordInStream('tenant:1', 'a.held', 'person');
    recordInStream('tenant:2', 'b.same', 'person');

    LegalHold::place('stdClass', 'person', 'litigation', 'counsel', 'tenant:1');

    $this->artisan('chronicle:prune', ['--before' => pruneEverythingBefore()])->assertExitCode(0);

    expect(Entry::query()->inStream('tenant:1')->count())->toBe(1)
        ->and(Entry::query()->inStream('tenant:2')->count())->toBe(0);
});

it('holds a subject in every stream when no stream is named', function () {
    recordInStream('tenant:1', 'a.held', 'person');
    recordInStream('tenant:2', 'b.held', 'person');
    recordInStream('tenant:2', 'b.free', 'other');

    LegalHold::place('stdClass', 'person');

    $this->artisan('chronicle:prune', ['--before' => pruneEverythingBefore()])->assertExitCode(0);

    expect(Entry::query()->count())->toBe(2)
        ->and(Entry::query()->where('subject_id', 'other')->exists())->toBeFalse();
});

it('reports a subject held in a stream, and in every stream by a hold without one', function () {
    LegalHold::place('stdClass', 'person-a', null, null, 'tenant:1');
    LegalHold::place('stdClass', 'person-b');

    expect(LegalHold::isHeld('stdClass', 'person-a', 'tenant:1'))->toBeTrue()
        ->and(LegalHold::isHeld('stdClass', 'person-a', 'tenant:2'))->toBeFalse()
        ->and(LegalHold::isHeld('stdClass', 'person-a'))->toBeTrue()
        ->and(LegalHold::isHeld('stdClass', 'person-b', 'tenant:2'))->toBeTrue()
        ->and(LegalHold::isHeld('stdClass', 'person-b'))->toBeTrue()
        ->and(LegalHold::isHeld('stdClass', 'person-c', 'tenant:1'))->toBeFalse();
});

it('does not place a hold twice, and returns the one that already covers the stream', function () {
    $global = LegalHold::place('stdClass', 'person');
    $scoped = LegalHold::place('stdClass', 'person', null, null, 'tenant:1');
    $again = LegalHold::place('stdClass', 'person');

    expect($scoped->id)->toBe($global->id)
        ->and($again->id)->toBe($global->id)
        ->and(LegalHold::query()->count())->toBe(1);
});

it('releases the hold of one stream and leaves the others', function () {
    LegalHold::place('stdClass', 'person', null, null, 'tenant:1');
    LegalHold::place('stdClass', 'person', null, null, 'tenant:2');

    expect(LegalHold::release('stdClass', 'person', 'tenant:1'))->toBe(1)
        ->and(LegalHold::isHeld('stdClass', 'person', 'tenant:1'))->toBeFalse()
        ->and(LegalHold::isHeld('stdClass', 'person', 'tenant:2'))->toBeTrue()
        ->and(LegalHold::release('stdClass', 'person'))->toBe(1)
        ->and(LegalHold::isHeld('stdClass', 'person'))->toBeFalse();
});

it('does not let naming a stream release a hold on every stream', function () {
    LegalHold::place('stdClass', 'person');

    expect(LegalHold::release('stdClass', 'person', 'tenant:1'))->toBe(0)
        ->and(LegalHold::isHeld('stdClass', 'person', 'tenant:1'))->toBeTrue();
});

it('places and releases a stream hold through the command', function () {
    $this->artisan('chronicle:legal-hold', ['action' => 'place', 'type' => 'stdClass', 'id' => 'person', '--stream' => 'tenant:1'])
        ->expectsOutputToContain('in stream [tenant:1]')
        ->assertExitCode(0);

    expect(LegalHold::query()->value('stream'))->toBe('tenant:1');

    $this->artisan('chronicle:legal-hold', ['action' => 'release', 'type' => 'stdClass', 'id' => 'person', '--stream' => 'tenant:1'])
        ->expectsOutputToContain('released')
        ->assertExitCode(0);

    expect(DB::table('chronicle_legal_holds')->whereNull('released_at')->count())->toBe(0);
});

it('keeps a legal hold placed before streams existing as a hold on every stream', function () {
    DB::table('chronicle_legal_holds')->insert([
        'id' => (string) Str::ulid(),
        'subject_type' => 'stdClass',
        'subject_id' => 'person',
        'placed_at' => now(),
    ]);

    expect(LegalHold::isHeld('stdClass', 'person', 'tenant:1'))->toBeTrue()
        ->and(LegalHold::isHeld('stdClass', 'person', 'default'))->toBeTrue();
});

it('refuses an erase while the subject is held in any stream', function () {
    LegalHold::place('stdClass', 'person', null, null, 'tenant:1');

    $this->artisan('chronicle:subject:erase', ['type' => 'stdClass', 'id' => 'person'])
        ->assertExitCode(1);
});
