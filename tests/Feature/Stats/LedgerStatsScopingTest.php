<?php

declare(strict_types=1);

use Chronicle\Facades\Chronicle;
use Chronicle\Query\LedgerStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function insertRawEntry(string $date, string $action = 'raw.action'): void
{
    $table = config('chronicle.tables.entries', 'chronicle_entries');

    // Derive sequence from the current head so raw inserts interleave cleanly
    // with entries created via Chronicle::record() (which assigns max+1).
    $sequence = (int) (DB::table($table)->max('sequence') ?? 0) + 1;

    DB::table($table)->insert([
        'id' => Str::ulid()->toString(),
        'actor_type' => 'system',
        'actor_id' => 'system',
        'action' => $action,
        'subject_type' => 'system',
        'subject_id' => 'system',
        'payload' => json_encode([], JSON_THROW_ON_ERROR),
        'payload_hash' => hash('sha256', '{}'),
        'chain_hash' => hash('sha256', 'raw-'.$sequence),
        'metadata' => json_encode([], JSON_THROW_ON_ERROR),
        'context' => json_encode([], JSON_THROW_ON_ERROR),
        'tags' => json_encode([], JSON_THROW_ON_ERROR),
        'diff' => json_encode(null, JSON_THROW_ON_ERROR),
        'sequence' => $sequence,
        'created_at' => $date,
    ]);
}

/**
 * A date after every entry the test records, a year from now. Not a fixed far
 * future one: MySQL's timestamp column ends in 2038.
 */
function futureEntryDate(): Carbon
{
    return Carbon::now('UTC')->addYear()->startOfDay();
}

it('compute() with no bounds returns all entries', function () {
    Chronicle::record()->actor('system')->action('a.created')->subject(ref('x'))->commit();
    Chronicle::record()->actor('system')->action('b.created')->subject(ref('x'))->commit();

    $stats = LedgerStats::compute();

    expect($stats->totalEntries())->toBe(2);
});

it('compute() respects a from bound', function () {
    insertRawEntry('2024-01-01 00:00:00', 'old.action');
    Chronicle::record()->actor('system')->action('new.action')->subject(ref('x'))->commit();

    $stats = LedgerStats::compute(from: Carbon::parse('2025-01-01'));

    expect($stats->totalEntries())->toBe(1);
});

it('compute() respects a to bound', function () {
    Chronicle::record()->actor('system')->action('a.created')->subject(ref('x'))->commit();
    insertRawEntry(futureEntryDate()->toDateTimeString(), 'future.action');

    $stats = LedgerStats::compute(to: Carbon::now());

    expect($stats->totalEntries())->toBe(1);
});

it('compute() respects both from and to bounds', function () {
    insertRawEntry('2023-01-01 00:00:00', 'too.old');
    Chronicle::record()->actor('system')->action('in.range')->subject(ref('x'))->commit();
    insertRawEntry(futureEntryDate()->toDateTimeString(), 'too.new');

    $stats = LedgerStats::compute(
        from: Carbon::parse('2025-01-01'),
        to: futureEntryDate()->subSecond(),
    );

    expect($stats->totalEntries())->toBe(1);
});

it('topActions() is scoped by from/to', function () {
    insertRawEntry('2023-01-01 00:00:00', 'old.action');
    Chronicle::record()->actor('system')->action('new.action')->subject(ref('x'))->commit();

    $stats = LedgerStats::compute(from: Carbon::parse('2025-01-01'));

    $actions = collect($stats->topActions())->pluck('action')->all();

    expect($actions)->toContain('new.action')
        ->and($actions)->not->toContain('old.action');
});

it('dailyActivity() is scoped to the full from/to window, not capped at 30 days', function () {
    // Insert an entry 60 days ago - outside the hardcoded 30-day window
    insertRawEntry(
        Carbon::now()->subDays(60)->format('Y-m-d H:i:s'),
        'old.action'
    );

    $stats = LedgerStats::compute(from: Carbon::now()->subDays(90));

    $dates = collect($stats->dailyActivity())->pluck('date')->all();

    expect($dates)->not->toBeEmpty('dailyActivity should include entries from 60 days ago');
});

it('checkpointCount() is scoped by the from/to window', function () {
    // chronicle:checkpoint requires at least one entry to exist
    Chronicle::record()->actor('system')->action('cp.test')->subject(ref('x'))->commit();
    $this->artisan('chronicle:checkpoint')->assertExitCode(0);

    $stats = LedgerStats::compute(
        from: Carbon::now()->addMinute(),  // window starts in the future
        to: Carbon::now()->addHour(),
    );

    expect($stats->checkpointCount())->toBe(0);
});
