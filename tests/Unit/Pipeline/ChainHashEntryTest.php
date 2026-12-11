<?php

declare(strict_types=1);

use Chronicle\Entry\PendingEntry;
use Chronicle\Hashing\ChainHasher;
use Chronicle\Pipeline\ChainHashEntry;
use Illuminate\Support\Facades\DB;

it('throws LogicException when called outside a DB transaction', function () {
    // RefreshDatabase wraps only the default connection in a transaction, so
    // Chronicle's own connection has none open here, on every driver. A mocked
    // DB facade would also replace the database manager the migrations roll
    // back through after the test.
    config(['chronicle.connection' => 'chronicle_testing']);

    expect(DB::connection('chronicle_testing')->transactionLevel())->toBe(0);

    $stage = new ChainHashEntry(new ChainHasher);
    $entry = new PendingEntry(['id' => 'test', 'payload_hash' => str_repeat('a', 64)]);

    $stage->process($entry);
})->throws(LogicException::class, 'DB transaction');
