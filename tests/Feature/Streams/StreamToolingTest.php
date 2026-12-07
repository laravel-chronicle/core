<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Entry\Entry;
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
