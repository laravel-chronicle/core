<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Events\EntryRejected;
use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Facades\Chronicle;
use Chronicle\Hashing\ChainHasher;
use Chronicle\Tests\Fakes\Streams\NotAResolver;
use Chronicle\Tests\Fakes\Streams\TenantStreamResolver;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    $this->useEloquentDriver();

    TenantStreamResolver::$current = null;
    TenantStreamResolver::$seen = null;
});

it('records into the default stream when no stream is named', function () {
    Chronicle::record()->actor('system')->action('plain.event')->subject(ref('ledger'))->commit();

    $entry = Entry::query()->firstOrFail();

    expect($entry->stream)->toBe('default')
        ->and((int) $entry->sequence)->toBe(1)
        // Today's genesis and hash inputs, and no stream in the hashed payload.
        ->and($entry->chain_hash)->toBe(hash('sha256', '0'.$entry->payload_hash))
        ->and($entry->payload)->not->toHaveKey('stream');
});

it('records into a named stream', function () {
    Chronicle::stream('tenant:12:live')->record()->actor('system')->action('plain.event')->subject(ref('ledger'))->commit();

    $entry = Entry::query()->firstOrFail();

    expect($entry->stream)->toBe('tenant:12:live')
        ->and($entry->payload['stream'])->toBe('tenant:12:live');
});

it('seeds a named stream from its own genesis, not the default one', function () {
    recordInStream('tenant:1');
    recordInStream('default');

    $named = Entry::query()->inStream('tenant:1')->firstOrFail();
    $default = Entry::query()->inStream('default')->firstOrFail();

    expect($named->chain_hash)->toBe(hash('sha256', ChainHasher::genesis('tenant:1').$named->payload_hash))
        ->and($named->chain_hash)->not->toBe(hash('sha256', '0'.$named->payload_hash))
        ->and($default->chain_hash)->toBe(hash('sha256', '0'.$default->payload_hash));
});

it('gives every stream its own sequence starting at 1', function () {
    recordInStream('tenant:1');
    recordInStream('tenant:2');
    recordInStream('tenant:1');
    recordInStream('default');
    recordInStream('tenant:2');
    recordInStream('tenant:1');

    $sequences = fn (string $stream): array => Entry::query()->inStream($stream)->orderBy('sequence')->pluck('sequence')->map(fn ($s) => (int) $s)->all();

    expect($sequences('tenant:1'))->toBe([1, 2, 3])
        ->and($sequences('tenant:2'))->toBe([1, 2])
        ->and($sequences('default'))->toBe([1]);
});

it('chains each stream to its own previous entry, whatever the others write in between', function () {
    recordInStream('tenant:1', 'a.first');
    recordInStream('tenant:2', 'b.first');
    recordInStream('tenant:1', 'a.second');

    [$first, $second] = Entry::query()->inStream('tenant:1')->orderBy('sequence')->get()->all();

    expect($second->chain_hash)->toBe(hash('sha256', $first->chain_hash.$second->payload_hash));
});

it('lets the builder name the stream on an entry it builds', function () {
    $payload = Chronicle::record()->stream('tenant:5')->actor('system')->action('plain.event')->subject(ref('ledger'))->build();

    expect($payload['stream'])->toBe('tenant:5');
});

it('leaves the stream out of a built entry that names none', function () {
    $payload = Chronicle::record()->actor('system')->action('plain.event')->subject(ref('ledger'))->build();

    expect($payload)->not->toHaveKey('stream');
});

it('refuses an invalid stream name when it is named', function () {
    Chronicle::stream('tenant 12');
})->throws(InvalidStreamException::class);

it('refuses an invalid stream name on the builder', function () {
    Chronicle::record()->stream('tenant/12');
})->throws(InvalidStreamException::class);

it('appends to the stream its resolver picks when none is named', function () {
    config(['chronicle.streams.resolver' => TenantStreamResolver::class]);

    Chronicle::record()->actor('system')->action('order.placed')->subject(ref('tenant-7:order-1'))->commit();
    Chronicle::record()->actor('system')->action('order.placed')->subject(ref('no-tenant'))->commit();

    expect(Entry::query()->where('subject_id', 'tenant-7:order-1')->value('stream'))->toBe('tenant:7')
        ->and(Entry::query()->where('subject_id', 'no-tenant')->value('stream'))->toBe('default');
});

it('passes the built entry to the resolver', function () {
    config(['chronicle.streams.resolver' => TenantStreamResolver::class]);

    Chronicle::record()->actor('system')->action('order.placed')->subject(ref('tenant-9:o-1'))->commit();

    $seen = TenantStreamResolver::$seen;

    expect($seen)->toHaveKeys(['id', 'actor_id', 'action', 'subject_id', 'metadata', 'context', 'tags'])
        ->and($seen['action'])->toBe('order.placed')
        ->and(Entry::query()->value('stream'))->toBe('tenant:9');
});

it('prefers an explicitly named stream over the resolver', function () {
    config(['chronicle.streams.resolver' => TenantStreamResolver::class]);
    TenantStreamResolver::$current = 'tenant:7';

    Chronicle::stream('platform')->record()->actor('system')->action('operator.login')->subject(ref('console'))->commit();

    expect(Entry::query()->value('stream'))->toBe('platform');
});

it('keeps an explicit default stream out of the resolver\'s hands', function () {
    config(['chronicle.streams.resolver' => TenantStreamResolver::class]);
    TenantStreamResolver::$current = 'tenant:7';

    Chronicle::stream('default')->record()->actor('system')->action('plain.event')->subject(ref('ledger'))->commit();

    $entry = Entry::query()->firstOrFail();

    expect($entry->stream)->toBe('default')
        ->and($entry->payload)->not->toHaveKey('stream');
});

it('records into the default stream when the resolver returns null or the default name', function (?string $resolved) {
    config(['chronicle.streams.resolver' => TenantStreamResolver::class]);
    TenantStreamResolver::$current = $resolved;

    Chronicle::record()->actor('system')->action('plain.event')->subject(ref('ledger'))->commit();

    $entry = Entry::query()->firstOrFail();

    expect($entry->stream)->toBe('default')
        ->and($entry->payload)->not->toHaveKey('stream');
})->with([
    'null' => [null],
    'the default name' => ['default'],
]);

it('rejects an entry whose resolver returns an invalid stream name', function () {
    config(['chronicle.streams.resolver' => TenantStreamResolver::class]);
    TenantStreamResolver::$current = 'not valid!';

    Event::fake([EntryRejected::class]);

    expect(fn () => Chronicle::record()->actor('system')->action('plain.event')->subject(ref('ledger'))->commit())
        ->toThrow(InvalidStreamException::class);

    Event::assertDispatched(EntryRejected::class);
    expect(Entry::query()->count())->toBe(0);
});

it('refuses a configured resolver that does not implement the contract', function () {
    config(['chronicle.streams.resolver' => NotAResolver::class]);

    Chronicle::record()->actor('system')->action('plain.event')->subject(ref('ledger'))->commit();
})->throws(InvalidStreamException::class, 'chronicle.streams.resolver');

it('lists the streams that have entries', function () {
    expect(Chronicle::streams())->toBe([]);

    recordInStream('tenant:2');
    recordInStream('default');
    recordInStream('tenant:1');
    recordInStream('tenant:2');

    expect(Chronicle::streams())->toBe(['default', 'tenant:1', 'tenant:2']);
});

it('keeps stream names that differ only in case apart', function () {
    recordInStream('Tenant:1');
    recordInStream('tenant:1');
    recordInStream('Tenant:1');

    expect(Entry::query()->inStream('Tenant:1')->count())->toBe(2)
        ->and(Entry::query()->inStream('tenant:1')->count())->toBe(1);
});

it('hands the stream to the array driver of Chronicle::fake()', function () {
    $fake = Chronicle::fake();

    Chronicle::stream('tenant:1')->record()->actor('system')->action('fake.event')->subject(ref('ledger'))->commit();
    Chronicle::record()->actor('system')->action('fake.event')->subject(ref('ledger'))->commit();

    $fake->assertRecorded(fn (array $entry): bool => $entry['stream'] === 'tenant:1');
    $fake->assertRecorded(fn (array $entry): bool => $entry['stream'] === 'default');
});
