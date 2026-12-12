<?php

declare(strict_types=1);

namespace Chronicle\Auth;

use Chronicle\Facades\Chronicle;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Event subscriber that records Laravel's authentication events as entries.
 *
 * The service provider subscribes it when `chronicle.auth_events.enabled` is
 * on. The dispatcher builds it again for each event, so a boot that subscribes
 * it touches nothing of the ledger.
 */
final class AuthEventRecorder
{
    /**
     * The events that can be recorded, and the action of their entries.
     *
     * @var array<class-string, string>
     */
    public const ACTIONS = [
        Login::class => 'auth.login',
        Logout::class => 'auth.logout',
        Failed::class => 'auth.failed',
        Lockout::class => 'auth.lockout',
        PasswordReset::class => 'auth.password_reset',
        Registered::class => 'auth.registered',
        Verified::class => 'auth.verified',
    ];

    /**
     * A login field with one of these in its name is never recorded.
     */
    protected const SECRETS = ['password', 'secret', 'token'];

    /**
     * The configured events, each with the method that records it.
     *
     * @return array<class-string, string>
     *
     * @throws InvalidArgumentException when the configuration names an event
     *                                  or an identifier that cannot be recorded
     */
    public function subscribe(): array
    {
        $this->identifiers();

        $listeners = [];

        foreach (Config::array('chronicle.auth_events.events', array_keys(self::ACTIONS)) as $event) {
            if (! is_string($event) || ! isset(self::ACTIONS[$event])) {
                throw new InvalidArgumentException(sprintf(
                    'Chronicle cannot record the auth event [%s] listed in chronicle.auth_events.events. Supported: %s.',
                    is_string($event) ? $event : get_debug_type($event),
                    implode(', ', array_keys(self::ACTIONS)),
                ));
            }

            $listeners[$event] = 'record';
        }

        return $listeners;
    }

    /**
     * @throws Throwable
     */
    public function record(Login|Logout|Failed|Lockout|PasswordReset|Registered|Verified $event): void
    {
        if ($event instanceof Failed || $event instanceof Lockout) {
            return;
        }

        $account = $this->account($event);

        // Laravel fires Logout for a guest too. Nobody signed out then.
        if ($account === null) {
            return;
        }

        Chronicle::record()
            ->actor($this->actor($event))
            ->action(self::ACTIONS[$event::class])
            ->subject($account)
            ->metadata($this->metadata($event))
            ->commit();
    }

    /**
     * The account an event is about. Laravel's docblocks say there always is
     * one, but a guard fires Logout with null when nobody is signed in.
     */
    protected function account(Login|Logout|PasswordReset|Registered|Verified $event): mixed
    {
        return $event->user;
    }

    /**
     * Who did it. A login or logout is the act of the account itself, whoever
     * the guard still holds. The other events are also fired for an account by
     * someone else, such as an administrator who registers a colleague.
     */
    protected function actor(Login|Logout|PasswordReset|Registered|Verified $event): mixed
    {
        if ($event instanceof Login || $event instanceof Logout) {
            return $event->user;
        }

        return Auth::user() ?? $event->user;
    }

    /**
     * @return array<string, mixed>
     */
    protected function metadata(Login|Logout|PasswordReset|Registered|Verified $event): array
    {
        return match (true) {
            $event instanceof Login => ['guard' => $event->guard, 'remember' => (bool) $event->remember],
            $event instanceof Logout => ['guard' => $event->guard],
            default => [],
        };
    }

    /**
     * The login fields to keep from failed logins and lockouts.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException
     */
    protected function identifiers(): array
    {
        $fields = [];

        foreach (Config::array('chronicle.auth_events.identifiers', []) as $field) {
            if (! is_string($field) || Str::contains($field, self::SECRETS, ignoreCase: true)) {
                throw new InvalidArgumentException(sprintf(
                    'Chronicle does not record the login field [%s] listed in chronicle.auth_events.identifiers. List fields that identify an account, such as email or username.',
                    is_string($field) ? $field : get_debug_type($field),
                ));
            }

            $fields[] = $field;
        }

        return $fields;
    }
}
