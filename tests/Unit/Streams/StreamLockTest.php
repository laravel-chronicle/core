<?php

declare(strict_types=1);

use Chronicle\Pipeline\ChainHashEntry;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Grammars\PostgresGrammar;

/**
 * The lock is only ever taken on PostgreSQL, so it is built on a connection
 * that quotes the way PostgreSQL does, whichever database the suite runs on.
 */
function postgresConnection(string $prefix = ''): Connection
{
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getTablePrefix')->andReturn($prefix);
    $connection->shouldReceive('getQueryGrammar')->andReturn(new PostgresGrammar($connection));

    return $connection;
}

it('keeps the default stream on the single-key advisory lock it always took', function () {
    $lock = ChainHashEntry::advisoryLock(postgresConnection(), 'default');

    // One key, computed in SQL from the table PostgreSQL resolves.
    expect($lock['sql'])->toStartWith('select pg_advisory_xact_lock(hashtext((select ')
        ->and($lock['sql'])->toEndWith('?::regclass)))')
        ->and(substr_count($lock['sql'], '?'))->toBe(1)
        ->and($lock['bindings'])->toBe(['"chronicle_entries"']);
});

it('keys any other stream on the table and the stream, in the two-key space', function () {
    $lock = ChainHashEntry::advisoryLock(postgresConnection(), 'tenant:12:live');

    // The same table key as the default stream, then the stream's own.
    expect($lock['sql'])->toStartWith('select pg_advisory_xact_lock(hashtext((select ')
        ->and($lock['sql'])->toEndWith('?::regclass)), hashtext(?))')
        ->and(substr_count($lock['sql'], '?'))->toBe(2)
        ->and($lock['bindings'])->toBe(['"chronicle_entries"', 'tenant:12:live']);
});

it('gives each stream its own lock key', function () {
    $db = postgresConnection();

    $a = ChainHashEntry::advisoryLock($db, 'tenant:1');
    $b = ChainHashEntry::advisoryLock($db, 'tenant:2');

    expect($a['bindings'])->not->toBe($b['bindings'])
        ->and($a['sql'])->not->toBe(ChainHashEntry::advisoryLock($db, 'default')['sql']);
});

it('prefixes the lock key with the table prefix of the connection', function () {
    $lock = ChainHashEntry::advisoryLock(postgresConnection('app_'), 'tenant:1');

    expect($lock['bindings'])->toBe(['"app_chronicle_entries"', 'tenant:1']);
});
