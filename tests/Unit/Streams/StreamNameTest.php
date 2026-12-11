<?php

declare(strict_types=1);

use Chronicle\Exceptions\InvalidStreamException;
use Chronicle\Hashing\ChainHasher;
use Chronicle\Streams\StreamName;

it('accepts names made of letters, digits and : . _ -', function (string $name) {
    expect(StreamName::validate($name))->toBe($name);
})->with([
    'default' => ['default'],
    'tenant and environment' => ['tenant:12:live'],
    'dotted' => ['platform.operators'],
    'underscore and dash' => ['Tenant_12-test'],
    'longest' => [str_repeat('a', 100)],
]);

it('rejects names outside the allowed set', function (string $name) {
    StreamName::validate($name);
})->with([
    'blank' => [''],
    'space' => ['tenant 12'],
    'slash' => ['tenant/12'],
    'unicode' => ['tenant-é'],
    'newline' => ["tenant\n12"],
    'trailing newline' => ["tenant:12\n"],
    'too long' => [str_repeat('a', 101)],
])->throws(InvalidStreamException::class);

it('rejects a name that is not a string', function () {
    StreamName::validate(12);
})->throws(InvalidStreamException::class, 'must be a string');

it('treats null as the default stream', function () {
    expect(StreamName::normalize(null))->toBe('default')
        ->and(StreamName::isDefault('default'))->toBeTrue()
        ->and(StreamName::isDefault('tenant:1'))->toBeFalse();
});

it('seeds the default stream from the genesis every ledger always used', function () {
    expect(ChainHasher::genesis())->toBe(ChainHasher::GENESIS)
        ->and(ChainHasher::genesis('default'))->toBe('0');
});

it('seeds every other stream from its own name', function () {
    expect(ChainHasher::genesis('tenant:1'))->toBe(hash('sha256', 'chronicle:stream:tenant:1'))
        ->and(ChainHasher::genesis('tenant:1'))->not->toBe(ChainHasher::genesis('tenant:2'))
        ->and(ChainHasher::genesis('tenant:1'))->not->toBe(ChainHasher::GENESIS);
});
