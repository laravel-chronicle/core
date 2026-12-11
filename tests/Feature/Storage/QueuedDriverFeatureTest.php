<?php

declare(strict_types=1);

use Chronicle\Entry\Entry;
use Chronicle\Events\EntryRecorded;
use Chronicle\Facades\Chronicle;
use Chronicle\Jobs\PersistChronicleEntryJob;
use Chronicle\Storage\QueuedDriver;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

it('does not write to the database synchronously when the queued driver is active', function () {
    Queue::fake();

    app('chronicle')->swapDriver(app(QueuedDriver::class));

    Chronicle::record()
        ->actor(ref('user-1'))
        ->action('invoice.sent')
        ->subject(ref('invoice-99'))
        ->commit();

    expect(Entry::count())->toBe(0);
    Queue::assertPushed(PersistChronicleEntryJob::class);
});

it('persists the entry when the job is processed synchronously', function () {
    config(['queue.default' => 'sync']);

    app('chronicle')->swapDriver(app(QueuedDriver::class));

    Chronicle::record()
        ->actor(ref('user-1'))
        ->action('invoice.sent')
        ->subject(ref('invoice-99'))
        ->commit();

    expect(Entry::count())->toBe(1)
        ->and(Entry::first()->action)->toBe('invoice.sent');
});

it('fires EntryRecorded after the queued entry is persisted', function () {
    config(['queue.default' => 'sync']);
    Event::fake([EntryRecorded::class]);

    app('chronicle')->swapDriver(app(QueuedDriver::class));

    Chronicle::record()
        ->actor(ref('user-1'))
        ->action('invoice.sent')
        ->subject(ref('invoice-99'))
        ->commit();

    Event::assertDispatched(EntryRecorded::class, function (EntryRecorded $event): bool {
        return $event->entry->exists
            && $event->entry->action === 'invoice.sent';
    });
});

it('keeps the queued entry when an EntryRecorded listener throws', function () {
    config(['queue.default' => 'sync']);
    Event::listen(EntryRecorded::class, fn () => throw new RuntimeException('listener failed'));

    app('chronicle')->swapDriver(app(QueuedDriver::class));

    // The job still fails, so the listener error is visible in failed_jobs,
    // but the entry was committed before the event fired.
    expect(fn () => Chronicle::record()
        ->actor(ref('user-1'))
        ->action('invoice.sent')
        ->subject(ref('invoice-99'))
        ->commit())->toThrow(RuntimeException::class, 'listener failed');

    expect(Entry::count())->toBe(1);
});

it('computes a valid chain hash when the job runs synchronously', function () {
    config(['queue.default' => 'sync']);

    app('chronicle')->swapDriver(app(QueuedDriver::class));

    Chronicle::record()->actor(ref('u1'))->action('a.created')->subject(ref('s1'))->commit();
    Chronicle::record()->actor(ref('u1'))->action('a.updated')->subject(ref('s1'))->commit();

    $entries = Entry::orderBy('id')->get();
    expect($entries)->toHaveCount(2);

    $first = $entries[0];
    $second = $entries[1];

    $expectedSecondChain = hash('sha256', $first->chain_hash.$second->payload_hash);
    expect($second->chain_hash)->toBe($expectedSecondChain);
});

it('serializes overlapping MySQL queue appends until the write commits or fails', function () {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires two MySQL sessions.');
    }

    config(['chronicle.connection' => 'chronicle_testing', 'chronicle.tables.entries' => 'entries']);
    $writer = DB::connection('chronicle_testing');
    $writer->setTablePrefix('chronicle_');
    $peer = DB::connection();
    $lock = 'chronicle:'.sha1($writer->getDatabaseName().'.chronicle_entries');
    $heldDuringInsert = [];
    $writer->beforeExecuting(function (string $sql) use ($peer, $lock, &$heldDuringInsert) {
        if (str_starts_with($sql, 'insert into `chronicle_entries`')) {
            $heldDuringInsert[] = (int) $peer->scalar('SELECT IS_FREE_LOCK(?)', [$lock]);
        }
    });

    $payload = validEntryPayload();
    $job = new PersistChronicleEntryJob($payload);
    try {
        app()->call([$job, 'handle']);
        expect((int) $peer->scalar('SELECT IS_FREE_LOCK(?)', [$lock]))->toBe(1);
        expect(fn () => app()->call([$job, 'handle']))->toThrow(UniqueConstraintViolationException::class);
        expect($heldDuringInsert)->toBe([0, 0])
            ->and((int) $peer->scalar('SELECT IS_FREE_LOCK(?)', [$lock]))->toBe(1)
            ->and($writer->table('entries')->where('id', $payload['id'])->count())->toBe(1);
    } finally {
        $writer->table('entries')->where('id', $payload['id'])->delete();
        $writer->setTablePrefix('');
        config(['chronicle.tables.entries' => 'chronicle_entries']);
    }
});
