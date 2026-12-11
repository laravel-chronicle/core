<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Encryption\EncryptBackfiller;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Testing\LedgerSeeder;
use Chronicle\Verification\IntegrityVerifier;

beforeEach(function () {
    $this->useEloquentDriver();
});

it('seeds a named stream and checkpoints it', function () {
    $seeded = LedgerSeeder::make()->stream('tenant:1')->count(10)->checkpointEvery(4)->seed();

    expect($seeded->entries)->toBe(10)
        ->and($seeded->checkpoints)->toBe(3)
        ->and(Entry::query()->inStream('tenant:1')->count())->toBe(10)
        ->and(Entry::query()->inStream('default')->count())->toBe(0)
        ->and(Checkpoint::query()->inStream('tenant:1')->count())->toBe(3)
        ->and(app(IntegrityVerifier::class)->forStream('tenant:1')->verify()->checked())->toBe(10);
});

it('keeps the seeder on the default stream unless told otherwise', function () {
    LedgerSeeder::make()->count(3)->seed();

    expect(Entry::query()->inStream('default')->count())->toBe(3);
});

it('re-baselines the encryption of one stream with its own genesis', function () {
    config([
        'chronicle.encryption.enabled' => false,
    ]);

    recordInStream('tenant:1', 'a.one');
    Chronicle::stream('tenant:1')->record()->actor(ref('a'))->action('a.two')->subject(ref('person'))->metadata(['email' => 'x@y.test'])->commit();
    recordInStream('tenant:2', 'b.one');
    Chronicle::stream('tenant:2')->record()->actor(ref('a'))->action('b.two')->subject(ref('person'))->metadata(['email' => 'x@y.test'])->commit();

    config([
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.fields' => ['metadata', 'context', 'diff'],
        'chronicle.encryption.kek.key' => base64_encode(random_bytes(32)),
        'chronicle.encryption.kek.id' => 'local',
    ]);

    $report = app(EncryptBackfiller::class)->run(null, 100, false, 'tenant:1');

    $verifier = app(IntegrityVerifier::class);

    expect($report->encrypted)->toBe(1)
        ->and($verifier->forStream('tenant:1')->verify()->isValid())->toBeTrue()
        // The other stream was not rewritten: it still holds the cleartext.
        ->and(Entry::query()->inStream('tenant:2')->where('action', 'b.two')->firstOrFail()->metadata)->toBe(['email' => 'x@y.test'])
        ->and($verifier->forStream('tenant:2')->verify()->isValid())->toBeTrue();
});

it('re-baselines every stream through the command, with a checkpoint each', function () {
    config(['chronicle.encryption.enabled' => false]);

    foreach (['tenant:1', 'tenant:2'] as $stream) {
        Chronicle::stream($stream)->record()->actor(ref('a'))->action('a.event')->subject(ref('person-'.$stream))->metadata(['email' => 'x@y.test'])->commit();
    }

    config([
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.fields' => ['metadata', 'context', 'diff'],
        'chronicle.encryption.kek.key' => base64_encode(random_bytes(32)),
        'chronicle.encryption.kek.id' => 'local',
    ]);

    $this->artisan('chronicle:encrypt-backfill', ['--all-streams' => true, '--force' => true])
        ->expectsOutputToContain('Stream [tenant:1]')
        ->expectsOutputToContain('Stream [tenant:2]')
        ->assertExitCode(0);

    $verifier = app(IntegrityVerifier::class);

    expect(Checkpoint::query()->orderBy('stream')->pluck('stream')->all())->toBe(['tenant:1', 'tenant:2'])
        ->and($verifier->forStream('tenant:1')->verify()->isValid())->toBeTrue()
        ->and($verifier->forStream('tenant:2')->verify()->isValid())->toBeTrue();
});
