<?php

declare(strict_types=1);

use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Entry\Entry;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Facades\Chronicle;
use Chronicle\Query\LedgerStats;
use Chronicle\Reports\ComplianceReport;

beforeEach(function () {
    $this->useEloquentDriver();

    recordInStream('default', 'd.one');
    recordInStream('tenant:1', 'a.one');
    recordInStream('tenant:1', 'a.two');
    recordInStream('tenant:2', 'b.one');
});

it('spans every stream unless the query is restricted', function () {
    expect(Chronicle::query()->count())->toBe(4)
        ->and(Chronicle::query()->inStream('tenant:1')->count())->toBe(2)
        ->and(Chronicle::query()->inStream('tenant:1')->action('a.two')->count())->toBe(1)
        ->and(Chronicle::query()->inStream('tenant:1')->action('b.one')->exists())->toBeFalse()
        ->and(Chronicle::stream('tenant:2')->query()->first()?->action)->toBe('b.one');
});

it('restricts the entry model with a scope', function () {
    expect(Entry::query()->inStream('tenant:1')->count())->toBe(2);
});

it('refuses an invalid stream name in a query', function () {
    Chronicle::query()->inStream('bad name');
})->throws(InvalidStreamException::class);

it('computes stats across every stream, or for one', function () {
    app(CheckpointCreator::class)->create('tenant:1');
    app(CheckpointCreator::class)->create('tenant:2');

    $all = LedgerStats::compute();
    $one = LedgerStats::compute(stream: 'tenant:1');
    $none = LedgerStats::compute(stream: 'tenant:9');

    expect($all->totalEntries())->toBe(4)
        ->and($all->checkpointCount())->toBe(2)
        ->and($one->totalEntries())->toBe(2)
        ->and($one->checkpointCount())->toBe(1)
        ->and(collect($one->topActions())->pluck('action')->sort()->values()->all())->toBe(['a.one', 'a.two'])
        ->and($none->isEmpty())->toBeTrue();
});

it('counts entries per stream', function () {
    expect(LedgerStats::countsByStream())->toBe(['tenant:1' => 2, 'default' => 1, 'tenant:2' => 1]);
});

it('reports on one stream and signs its name', function () {
    $path = storage_path('chronicle-test-report-'.uniqid().'.html');

    $result = app(ComplianceReport::class)->generate($path, stream: 'tenant:1');

    $html = (string) file_get_contents($path);
    @unlink($path);

    $last = Entry::query()->inStream('tenant:1')->orderByDesc('sequence')->firstOrFail();

    expect($result->entryCount)->toBe(2)
        ->and($result->stream)->toBe('tenant:1')
        ->and($result->chainHead)->toBe($last->chain_hash)
        ->and($html)->toContain('&quot;stream&quot;:&quot;tenant:1&quot;')
        ->and(app(ComplianceReport::class)->verify($result->reportHash, $result->signature, $result->algorithm, $result->keyId))->toBeTrue();
});

it('reports on the default stream as it always did', function () {
    $path = storage_path('chronicle-test-report-'.uniqid().'.html');

    $result = app(ComplianceReport::class)->generate($path);

    @unlink($path);

    expect($result->entryCount)->toBe(1)
        ->and($result->stream)->toBe('default');
});
