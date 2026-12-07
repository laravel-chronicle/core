<?php

declare(strict_types=1);

/*
 * A concurrent Chronicle writer on PostgreSQL, in a process of its own.
 *
 * It does what ChainHashEntry and the database driver do in one transaction -
 * take the advisory lock of its stream, read the stream's head with a row lock,
 * append the next entry - then prints "appended", holds the transaction open
 * for the given number of milliseconds and commits.
 *
 * Usage: php chain-writer.php <lock key> <entries table> <hold ms> [stream]
 * The stream defaults to "default", whose lock is keyed on the lock key alone.
 * Connection: CHRONICLE_RACE_DSN, CHRONICLE_RACE_USERNAME, CHRONICLE_RACE_PASSWORD.
 */

use Chronicle\Hashing\ChainHasher;
use Illuminate\Support\Str;

require __DIR__.'/../../../vendor/autoload.php';

[, $lockKey, $table, $holdMs] = $argv;
$stream = $argv[4] ?? 'default';

$pdo = new PDO(
    (string) getenv('CHRONICLE_RACE_DSN'),
    (string) getenv('CHRONICLE_RACE_USERNAME'),
    (string) getenv('CHRONICLE_RACE_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$pdo->beginTransaction();

if ($stream === 'default') {
    $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute([$lockKey]);
} else {
    $pdo->prepare('select pg_advisory_xact_lock(hashtext(?), hashtext(?))')->execute([$lockKey, $stream]);
}

$headQuery = $pdo->prepare("select sequence, chain_hash from \"{$table}\" where stream = ? order by sequence desc limit 1 for update");
$headQuery->execute([$stream]);
$head = $headQuery->fetch(PDO::FETCH_ASSOC);

$payload = json_encode(['action' => 'race.concurrent']);
$payloadHash = hash('sha256', (string) $payload);
$sequence = is_array($head) ? (int) $head['sequence'] + 1 : 1;
$previous = is_array($head) ? (string) $head['chain_hash'] : ChainHasher::genesis($stream);

$pdo->prepare("insert into \"{$table}\" (id, actor_type, actor_id, action, subject_type, subject_id, payload, payload_hash, chain_hash, stream, sequence, created_at) values (?, 'system', 'system', 'race.concurrent', 'system', 'ledger', ?, ?, ?, ?, ?, now())")
    ->execute([
        strtolower((string) Str::ulid()),
        $payload,
        $payloadHash,
        (new ChainHasher)->hash($previous, $payloadHash),
        $stream,
        $sequence,
    ]);

fwrite(STDOUT, "appended\n");

usleep((int) $holdMs * 1000);

$pdo->commit();

fwrite(STDOUT, "committed\n");
