<?php

declare(strict_types=1);

use Chronicle\Contracts\EntryExtension;
use Chronicle\Entry\Entry;
use Chronicle\Entry\PendingEntry;
use Chronicle\Events\EntryRejected;
use Chronicle\Exceptions\AuthEventNotRecordedException;
use Chronicle\Exceptions\UnauthenticatedActorException;
use Chronicle\Facades\Chronicle;
use Chronicle\Jobs\PersistChronicleEntryJob;
use Chronicle\Pipeline\ExtensionStage;
use Chronicle\Policy\OnlyAuthenticatedUsersPolicy;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

/*
 * Sign-in does not depend on the ledger: what cannot be recorded is reported,
 * and the request goes on as it would without Chronicle.
 */

beforeEach(function () {
    $this->useEloquentDriver();
    [$this->a] = authUsers();
    Exceptions::fake();

    Route::middleware('web')->group(function () {
        Route::get('/in', fn () => Auth::attempt(['email' => 'a@example.com', 'password' => request('p')]) ? 'ok' : 'bad credentials');
        Route::get('/out', function () {
            Auth::logout();

            return 'out';
        });
        Route::get('/who', fn () => Auth::id() ?? 'guest');
    });
});

/**
 * Make every entry fail to be written with this exception.
 */
function breakLedger(Throwable $e): void
{
    Chronicle::extendEntry(new class($e) implements EntryExtension
    {
        public function __construct(private readonly Throwable $e) {}

        public function stage(): ExtensionStage
        {
            return ExtensionStage::VALIDATE;
        }

        public function process(PendingEntry $entry): PendingEntry
        {
            throw $this->e;
        }
    });
}

function deadlockOn(string $connection): QueryException
{
    return new QueryException($connection, 'insert into entries', [], new PDOException('Deadlock found when trying to get lock'));
}

it('signs in when the entry cannot be written', function () {
    breakLedger(new RuntimeException('ledger down'));
    recordAuthEvents();

    $this->get('/in?p=secret-pw')->assertOk()->assertSee('ok');
    $this->get('/who')->assertSee('1');

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (AuthEventNotRecordedException $e) => str_contains($e->getMessage(), 'auth.login')
        && $e->getPrevious()?->getMessage() === 'ledger down');
    expect(Entry::query()->count())->toBe(0);
});

it('answers a wrong password as usual when the entry cannot be written', function () {
    breakLedger(new RuntimeException('ledger down'));
    recordAuthEvents();

    $this->get('/in?p=wrong-pw')->assertOk()->assertSee('bad credentials');

    Exceptions::assertReportedCount(1);
});

it('signs out when the entry cannot be written', function () {
    $this->get('/in?p=secret-pw');
    breakLedger(new RuntimeException('ledger down'));
    recordAuthEvents();

    $this->get('/out')->assertOk()->assertSee('out');
    $this->get('/who')->assertSee('guest');

    Exceptions::assertReportedCount(1);
});

it('answers a wrong password as usual when a policy refuses guests', function () {
    Event::fake([EntryRejected::class]);
    Chronicle::extendEntry(new class extends OnlyAuthenticatedUsersPolicy
    {
        protected function isRunningInConsole(): bool
        {
            return false;
        }
    });
    recordAuthEvents();

    $this->get('/in?p=wrong-pw')->assertOk()->assertSee('bad credentials');

    Event::assertDispatchedTimes(EntryRejected::class, 1);
    Exceptions::assertReported(fn (AuthEventNotRecordedException $e) => $e->getPrevious() instanceof UnauthenticatedActorException);
});

it('passes on a deadlock that undid the transaction of the application', function () {
    breakLedger(deadlockOn('testing'));
    recordAuthEvents();

    // The database has rolled back all of the transaction, not only the entry.
    // Going on would commit the rest of it as if nothing was lost.
    expect(fn () => DB::transaction(fn () => event(new Registered($this->a))))->toThrow(DeadlockException::class);

    Exceptions::assertReportedCount(0);
});

it('passes on an error that ended the transaction of the application', function () {
    // What Laravel does when the server drops the connection: the savepoint
    // cannot be rolled back, and no transaction is open anymore.
    Chronicle::extendEntry(new class implements EntryExtension
    {
        public function stage(): ExtensionStage
        {
            return ExtensionStage::VALIDATE;
        }

        public function process(PendingEntry $entry): PendingEntry
        {
            $pdo = DB::connection()->getPdo();
            $pdo->rollBack();
            DB::connection()->setPdo($pdo);

            throw new RuntimeException('server has gone away');
        }
    });
    recordAuthEvents();

    expect(fn () => DB::transaction(fn () => event(new Registered($this->a))))
        ->toThrow(RuntimeException::class, 'server has gone away');

    Exceptions::assertReportedCount(0);
});

it('reports a deadlock on a connection the application has no transaction on', function () {
    breakLedger(deadlockOn('chronicle_testing'));
    recordAuthEvents();

    DB::transaction(fn () => event(new Registered($this->a)));

    Exceptions::assertReportedCount(1);
});

it('records through the queued driver', function () {
    Queue::fake();
    config(['chronicle.driver' => 'queued']);
    app('chronicle')->resetDriver();
    recordAuthEvents();

    $this->get('/in?p=secret-pw')->assertOk();

    Queue::assertPushed(PersistChronicleEntryJob::class, 1);
    Exceptions::assertReportedCount(0);
});

it('reports an error that Laravel does not report by itself', function () {
    // As from a stream resolver that looks up the tenant with firstOrFail().
    breakLedger(new ModelNotFoundException('no tenant'));
    recordAuthEvents();

    $this->get('/in?p=wrong-pw')->assertOk();

    Exceptions::assertReported(fn (AuthEventNotRecordedException $e) => str_contains($e->getMessage(), 'auth.failed')
        && $e->getPrevious() instanceof ModelNotFoundException);
});
