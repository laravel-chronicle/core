<?php

declare(strict_types=1);

use Chronicle\Auth\AuthEventRecorder;
use Illuminate\Support\Facades\Event;

trait EnablesAuthEvents
{
    public function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        // Only `enabled`, as in a config that was published and trimmed.
        $app['config']->set('chronicle.auth_events', ['enabled' => true]);
    }
}

uses(EnablesAuthEvents::class);

it('is subscribed at boot when enabled', function (string $event) {
    expect(Event::getRawListeners()[$event] ?? [])->toBe([[AuthEventRecorder::class, 'record']]);
})->with(fn () => array_keys(AuthEventRecorder::ACTIONS));
