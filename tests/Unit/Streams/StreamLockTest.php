<?php

declare(strict_types=1);

use Chronicle\Pipeline\ChainHashEntry;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Support\Facades\DB;

it('keeps the default stream on the single-key advisory lock it always took', function () {
    $lock = ChainHashEntry::advisoryLock(DB::connection(), 'default');

    // One key, computed in SQL from the table PostgreSQL resolves.
    expect($lock['sql'])->toStartWith('select pg_advisory_xact_lock(hashtext((select ')
        ->and($lock['sql'])->toEndWith('?::regclass)))')
        ->and(substr_count($lock['sql'], '?'))->toBe(1)
        ->and($lock['bindings'])->toBe(['"chronicle_entries"']);
});

it('keys any other stream on the table and the stream, in the two-key space', function () {
    $lock = ChainHashEntry::advisoryLock(DB::connection(), 'tenant:12:live');

    // The same table key as the default stream, then the stream's own.
    expect($lock['sql'])->toStartWith('select pg_advisory_xact_lock(hashtext((select ')
        ->and($lock['sql'])->toEndWith('?::regclass)), hashtext(?))')
        ->and(substr_count($lock['sql'], '?'))->toBe(2)
        ->and($lock['bindings'])->toBe(['"chronicle_entries"', 'tenant:12:live']);
});

it('gives each stream its own lock key', function () {
    $db = DB::connection();

    $a = ChainHashEntry::advisoryLock($db, 'tenant:1');
    $b = ChainHashEntry::advisoryLock($db, 'tenant:2');

    expect($a['bindings'])->not->toBe($b['bindings'])
        ->and($a['sql'])->not->toBe(ChainHashEntry::advisoryLock($db, 'default')['sql']);
});

it('prefixes the lock key with the table prefix of the connection', function () {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getTablePrefix')->andReturn('app_');
    $connection->shouldReceive('getQueryGrammar')->andReturn(new PostgresGrammar($connection));

    $lock = ChainHashEntry::advisoryLock($connection, 'tenant:1');

    expect($lock['bindings'])->toBe(['"app_chronicle_entries"', 'tenant:1']);
});
