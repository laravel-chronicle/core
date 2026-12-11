<?php

declare(strict_types=1);

use PHPUnit\Framework\ExpectationFailedException;

// MySQL's json type stores object keys in its own order (shorter keys first),
// so a decoded column can come back in another order than it was written.

it('matches an array whose keys come back in another order', function () {
    expect(['new' => 750, 'old' => 500])->toBeInAnyKeyOrder(['old' => 500, 'new' => 750]);
});

it('ignores key order in nested arrays too', function () {
    expect(['total' => ['new' => 750, 'old' => 500]])->toBeInAnyKeyOrder(['total' => ['old' => 500, 'new' => 750]]);
});

it('still compares the values strictly', function () {
    expect(fn () => expect(['new' => 1, 'old' => 0])->toBeInAnyKeyOrder(['old' => false, 'new' => true]))
        ->toThrow(ExpectationFailedException::class);
});

it('keeps the order of a list', function () {
    expect(fn () => expect(['b', 'a'])->toBeInAnyKeyOrder(['a', 'b']))
        ->toThrow(ExpectationFailedException::class);
});
