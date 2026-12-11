<?php

declare(strict_types=1);

use Chronicle\Entry\PendingEntry;
use Chronicle\Pipeline\ChainPlaceTaken;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

function streamUniqueViolation(string $driverMessage): UniqueConstraintViolationException
{
    $pdo = new PDOException('SQLSTATE[23000]: Integrity constraint violation: '.$driverMessage);
    $pdo->errorInfo = ['23000', 1, $driverMessage];

    return new UniqueConstraintViolationException('testing', 'insert into "chronicle_entries" ("id") values (?)', [], $pdo);
}

it('recognises a lost place in a stream\'s chain from the driver\'s error', function (string $driverMessage) {
    expect(ChainPlaceTaken::by(streamUniqueViolation($driverMessage), DB::connection()))->toBeTrue();
})->with([
    'PostgreSQL' => "ERROR:  duplicate key value violates unique constraint \"chronicle_entries_stream_sequence_unique\"\nDETAIL:  Key (stream, sequence)=(tenant:1, 2) already exists.",
    'MySQL' => "Duplicate entry 'tenant:1-2' for key 'chronicle_entries.chronicle_entries_stream_sequence_unique'",
    'MariaDB' => "Duplicate entry 'tenant:1-2' for key 'chronicle_entries_stream_sequence_unique'",
    'SQLite' => 'UNIQUE constraint failed: chronicle_entries.stream, chronicle_entries.sequence',
]);

it('does not take a unique violation on another table\'s stream index for a lost place', function () {
    $e = streamUniqueViolation('ERROR:  duplicate key value violates unique constraint "old_chronicle_entries_stream_sequence_unique"');

    expect(ChainPlaceTaken::by($e, DB::connection()))->toBeFalse();
});

it('keeps the stream out of the hashed payload of the default stream', function () {
    $default = new PendingEntry(['id' => 'x']);
    $named = new PendingEntry(['id' => 'x', 'stream' => 'tenant:1']);

    expect($default->stream())->toBe('default')
        ->and($default->toDatabasePayload()['stream'])->toBe('default')
        ->and($default->attributes())->not->toHaveKey('stream')
        ->and($named->stream())->toBe('tenant:1')
        ->and($named->toDatabasePayload()['stream'])->toBe('tenant:1');
});
