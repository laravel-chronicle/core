<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Facades\Chronicle;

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
