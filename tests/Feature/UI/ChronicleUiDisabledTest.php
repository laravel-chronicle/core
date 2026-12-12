<?php

declare(strict_types=1);

use Chronicle\Http\Middleware\ChronicleUiEnabled;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('ChronicleUiEnabled aborts with 404 when disabled', function (mixed $off) {
    config(['chronicle.ui.enabled' => $off]);

    $middleware = new ChronicleUiEnabled;
    $request = Request::create('/chronicle');

    expect(fn () => $middleware->handle($request, fn () => response('ok')))
        ->toThrow(HttpException::class);
})->with([false, '0', '']);

it('ChronicleUiEnabled passes through when enabled', function (mixed $on) {
    config(['chronicle.ui.enabled' => $on]);

    $middleware = new ChronicleUiEnabled;
    $request = Request::create('/chronicle');

    $response = $middleware->handle($request, fn () => response('ok'));
    expect($response->getContent())->toBe('ok');
})->with([true, '1']);
