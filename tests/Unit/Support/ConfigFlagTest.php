<?php

declare(strict_types=1);

use Chronicle\Support\ConfigFlag;

it('reads an on/off setting the way people write it in .env', function (mixed $value, bool $expected) {
    config(['chronicle.ui.enabled' => $value]);

    expect(ConfigFlag::enabled('chronicle.ui.enabled'))->toBe($expected);
})->with([
    'true' => [true, true],
    '1' => ['1', true],
    'integer 1' => [1, true],
    'on' => ['on', true],
    'yes' => ['yes', true],
    'false' => [false, false],
    '0' => ['0', false],
    'integer 0' => [0, false],
    'off' => ['off', false],
    'no' => ['no', false],
    'empty' => ['', false],
    'null' => [null, false],
]);

it('is off when the setting is missing', function () {
    config(['chronicle.ui' => []]);

    expect(ConfigFlag::enabled('chronicle.ui.enabled'))->toBeFalse();
});

it('refuses a value that is neither on nor off', function (mixed $value, string $shown) {
    config(['chronicle.ui.enabled' => $value]);

    expect(fn () => ConfigFlag::enabled('chronicle.ui.enabled'))
        ->toThrow(function (InvalidArgumentException $e) use ($shown) {
            expect($e->getMessage())->toContain('chronicle.ui.enabled')->toContain($shown);
        });
})->with([
    'a typo' => ['ture', 'ture'],
    'another number' => ['2', '2'],
    'an array' => [['1'], 'array'],
]);
