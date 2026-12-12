<?php

declare(strict_types=1);

use Chronicle\Auth\AuthEventRecorder;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

trait EnablesWithOne
{
    public function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // What env() returns for CHRONICLE_AUTH_EVENTS=1 and CHRONICLE_UI_ENABLED=1.
        $app['config']->set('chronicle.auth_events', ['enabled' => '1']);
        $app['config']->set('chronicle.ui.enabled', '1');
    }
}

uses(EnablesWithOne::class);

it('boots with the auth events turned on', function () {
    expect(Event::getRawListeners()[Login::class] ?? [])->toBe([[AuthEventRecorder::class, 'record']]);
});

it('boots with the web interface turned on', function () {
    expect(Route::has('chronicle.entries.index'))->toBeTrue();
});
