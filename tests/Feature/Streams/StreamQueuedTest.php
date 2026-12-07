<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Jobs\PersistChronicleEntryJob;
use Chronicle\Storage\QueuedDriver;
use Chronicle\Tests\Fakes\Streams\TenantStreamResolver;
use Chronicle\Verification\IntegrityVerifier;
use Illuminate\Support\Facades\Queue;

it('dispatches the default stream under the configured message group, exactly as before', function () {
    $options = sqsOptionsFor(new PersistChronicleEntryJob(validEntryPayload()), 'chronicle.fifo');
    $explicit = sqsOptionsFor(new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => 'default']), 'chronicle.fifo');

    expect($options['MessageGroupId'])->toBe('chronicle')
        ->and($explicit['MessageGroupId'])->toBe('chronicle');
});

it('dispatches each stream under a group of its own, prefixed with the configured one', function () {
    $a = sqsOptionsFor(new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => 'tenant:1']), 'chronicle.fifo');
    $b = sqsOptionsFor(new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => 'tenant:2']), 'chronicle.fifo');
    $again = sqsOptionsFor(new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => 'tenant:1']), 'chronicle.fifo');

    expect($a['MessageGroupId'])->toBe('chronicle:tenant:1')
        ->and($b['MessageGroupId'])->toBe('chronicle:tenant:2')
        ->and($again['MessageGroupId'])->toBe($a['MessageGroupId']);
});

it('keeps the configured group as the prefix of every stream\'s group', function () {
    config(['chronicle.queue.message_group' => 'app-ledger']);

    $options = sqsOptionsFor(new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => 'tenant:1']), 'chronicle.fifo');

    expect($options['MessageGroupId'])->toBe('app-ledger:tenant:1');
});

it('falls back to the default prefix when the configured group would be stripped', function () {
    config(['chronicle.queue.message_group' => '0']);

    $options = sqsOptionsFor(new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => 'tenant:1']), 'chronicle.fifo');

    expect($options['MessageGroupId'])->toBe('chronicle:tenant:1');
});

it('stays within the 128 characters SQS allows for a group, and keeps streams apart', function () {
    config(['chronicle.queue.message_group' => str_repeat('g', 60)]);

    $a = sqsOptionsFor(new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => str_repeat('a', 100)]), 'chronicle.fifo');
    $b = sqsOptionsFor(new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => str_repeat('a', 99).'b']), 'chronicle.fifo');

    expect(strlen($a['MessageGroupId']))->toBeLessThanOrEqual(128)
        ->and(strlen($b['MessageGroupId']))->toBeLessThanOrEqual(128)
        ->and($a['MessageGroupId'])->not->toBe($b['MessageGroupId'])
        ->and($a['MessageGroupId'])->toStartWith(str_repeat('g', 60));
});

it('lets onGroup() override the per-stream group', function () {
    $job = (new PersistChronicleEntryJob([...validEntryPayload(), 'stream' => 'tenant:1']))->onGroup('explicit-group');

    expect(sqsOptionsFor($job, 'chronicle.fifo')['MessageGroupId'])->toBe('explicit-group');
});

it('dispatches the job of an entry with the stream it was recorded in', function () {
    Queue::fake();

    app('chronicle')->swapDriver(app(QueuedDriver::class));

    Chronicle::stream('tenant:4')->record()->actor('system')->action('q.event')->subject(ref('ledger'))->commit();
    Chronicle::record()->actor('system')->action('q.event')->subject(ref('ledger'))->commit();

    $groups = [];

    Queue::assertPushed(PersistChronicleEntryJob::class, function (PersistChronicleEntryJob $job) use (&$groups): bool {
        $groups[] = $job->messageGroup();

        return true;
    });

    expect($groups)->toBe(['chronicle:tenant:4', 'chronicle']);
});

it('resolves the stream when the entry is dispatched and persists it in that stream', function () {
    config(['queue.default' => 'sync', 'chronicle.streams.resolver' => TenantStreamResolver::class]);
    TenantStreamResolver::$current = 'tenant:6';

    app('chronicle')->swapDriver(app(QueuedDriver::class));

    Chronicle::record()->actor('system')->action('q.event')->subject(ref('ledger'))->commit();

    TenantStreamResolver::$current = null;

    Chronicle::stream('tenant:6')->record()->actor('system')->action('q.event')->subject(ref('ledger'))->commit();

    $entries = Entry::query()->orderBy('sequence')->get();

    expect($entries->pluck('stream')->unique()->all())->toBe(['tenant:6'])
        ->and($entries->pluck('sequence')->map(fn ($s) => (int) $s)->all())->toBe([1, 2])
        ->and(app(IntegrityVerifier::class)->forStream('tenant:6')->verify()->isValid())->toBeTrue();
});

it('persists a queued default-stream entry exactly as before', function () {
    config(['queue.default' => 'sync']);

    app('chronicle')->swapDriver(app(QueuedDriver::class));

    Chronicle::record()->actor('system')->action('q.event')->subject(ref('ledger'))->commit();

    $entry = Entry::query()->firstOrFail();

    expect($entry->stream)->toBe('default')
        ->and($entry->payload)->not->toHaveKey('stream')
        ->and($entry->chain_hash)->toBe(hash('sha256', '0'.$entry->payload_hash));
});
