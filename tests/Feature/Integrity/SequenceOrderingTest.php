<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Testing\LedgerSeeder;
use Chronicle\Verification\IntegrityVerifier;
use Chronicle\Verification\VerificationFailure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->useEloquentDriver();
});

it('assigns a contiguous monotonic sequence in commit order', function () {
    foreach (['a.one', 'a.two', 'a.three'] as $action) {
        Chronicle::record()
            ->actor(ref('actor-1'))
            ->action($action)
            ->subject(ref('subject-1'))
            ->commit();
    }

    $sequences = Entry::query()->orderBy('sequence')->pluck('sequence')->all();

    expect($sequences)->toBe([1, 2, 3]);
});

it('orders the chain by sequence so verification passes regardless of ulid sort', function () {
    foreach (range(1, 5) as $i) {
        Chronicle::record()
            ->actor(ref('actor-1'))
            ->action("a.$i")
            ->subject(ref('subject-1'))
            ->commit();
    }

    // Force ULID order to disagree with sequence order: give the first entry
    // (sequence 1) the lexicographically-largest id, simulating a same-millisecond
    // cross-process ULID collision.
    $first = Entry::query()->orderBy('sequence')->first();
    Entry::query()->whereKey($first->id)->update(['id' => (string) Str::ulid()]);

    $verifier = app(IntegrityVerifier::class);
    $result = $verifier->verify();

    expect($result->isValid())->toBeTrue();
});

it('verifies the ledger in ordered pages of 1000 entries', function () {
    LedgerSeeder::make()->count(1001)->seed();

    DB::enableQueryLog();
    try {
        $result = app(IntegrityVerifier::class)->verify();
        $pages = collect(DB::getQueryLog())->pluck('query')->filter(
            fn (string $query) => str_ends_with($query, 'asc limit 1000')
        );
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($pages)->toHaveCount(2)
        ->and($result->isValid())->toBeTrue()
        ->and($result->checked())->toBe(1001);
});

it('leaves entries appended during a full verification for the next run', function () {
    LedgerSeeder::make()->count(1000)->seed();

    $result = app(IntegrityVerifier::class)->verify(function (int $processed) {
        if ($processed === 1) {
            LedgerSeeder::make()->count(1)->seed();
        }
    });

    expect($result->isValid())->toBeTrue()
        ->and($result->checked())->toBe(1000)
        ->and(app(IntegrityVerifier::class)->verify()->checked())->toBe(1001);
});

it('reports a discontinuous segment when the pinned tip disappears before its page is read', function () {
    LedgerSeeder::make()->count(1001)->seed();

    $result = app(IntegrityVerifier::class)->verify(function (int $processed) {
        if ($processed === 1) {
            Entry::query()->where('sequence', 1001)->delete();
        }
    });

    expect($result->failureType())->toBe(VerificationFailure::SegmentDiscontinuous->value);
});

it('detects a broken chain at the first entry on the second page', function () {
    LedgerSeeder::make()->count(1001)->seed();
    $boundary = Entry::query()->where('sequence', 1001)->firstOrFail();
    Entry::query()->whereKey($boundary->id)->update(['chain_hash' => str_repeat('0', 64)]);

    $result = app(IntegrityVerifier::class)->verify();

    expect($result->failureType())->toBe(VerificationFailure::ChainHashMismatch->value)
        ->and($result->entryId())->toBe($boundary->id);
});

it('rejects a second entry that forks the chain head', function () {
    Chronicle::record()->actor(ref('a'))->action('a.one')->subject(ref('s'))->commit();

    $head = Entry::query()->orderByDesc('sequence')->first();

    // Attempt to insert a forked row reusing the head's sequence number. In a
    // savepoint: on PostgreSQL the violation aborts the transaction the test
    // runs in, and the migrations roll back through it after the test.
    expect(fn () => DB::transaction(fn () => DB::table('chronicle_entries')->insert([
        'id' => (string) Str::ulid(),
        'actor_type' => 'x', 'actor_id' => 'x', 'action' => 'fork',
        'subject_type' => 'x', 'subject_id' => 'x',
        'payload' => '{}', 'payload_hash' => str_repeat('0', 64),
        'chain_hash' => str_repeat('1', 64),
        'metadata' => '[]', 'context' => '[]', 'tags' => '[]', 'diff' => null,
        'correlation_id' => null, 'checkpoint_id' => null,
        'sequence' => $head->sequence,
        'created_at' => now(),
    ])))->toThrow(QueryException::class);
});
