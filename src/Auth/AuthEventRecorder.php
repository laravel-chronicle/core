<?php

declare(strict_types=1);

namespace Chronicle\Auth;

use Chronicle\Contracts\ReferenceResolver;
use Chronicle\Encryption\SubjectKeyManager;
use Chronicle\Exceptions\AuthEventNotRecordedException;
use Chronicle\Facades\Chronicle;
use Chronicle\Support\Reference;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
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
    use DetectsConcurrencyErrors;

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
    protected const SECRETS = ['password', 'passwd', 'passcode', 'passphrase', 'pwd', 'secret', 'token'];

    /**
     * Nor is one with one of these as a word of its own in its name, as in
     * `pin_code` or `userPin`. They are also part of harmless names, such as
     * `shipping_id`.
     */
    protected const SECRET_WORDS = ['pass', 'pin', 'otp'];

    protected const IDENTIFIER_MAX_LENGTH = 255;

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
     * Record the event. An entry that cannot be written is reported, and the
     * request goes on: signing in must not depend on the ledger. Throwing would
     * not keep anyone out either, as the session is written before Login fires.
     *
     * @throws Throwable when the error undid a transaction of the application
     */
    public function record(Login|Logout|Failed|Lockout|PasswordReset|Registered|Verified $event): void
    {
        $levels = $this->transactionLevels();

        try {
            $this->write($event);
        } catch (Throwable $e) {
            if ($this->undidOpenTransaction($e, $levels)) {
                throw $e;
            }

            report(AuthEventNotRecordedException::for(self::ACTIONS[$event::class], $e));
        }
    }

    /**
     * @throws Throwable
     */
    protected function write(Login|Logout|Failed|Lockout|PasswordReset|Registered|Verified $event): void
    {
        $account = $this->account($event);

        // Laravel fires Logout for a guest too. Nobody signed out then.
        if ($event instanceof Logout && $account === null) {
            return;
        }

        $subject = $account === null ? $this->guest() : app(ReferenceResolver::class)->resolve($account);

        Chronicle::record()
            ->actor($this->actor($event))
            ->action(self::ACTIONS[$event::class])
            ->subject($subject)
            ->metadata($this->metadata($event, $subject))
            ->commit();
    }

    /**
     * How deep in transactions each connection is.
     *
     * @return array<string, int>
     */
    protected function transactionLevels(): array
    {
        return array_map(fn (Connection $connection): int => $connection->transactionLevel(), DB::getConnections());
    }

    /**
     * Whether the error undid a transaction of the application. Its work is
     * gone, and going on would let it commit the rest as if nothing was lost.
     *
     * Either the transaction is no longer open, as when the server dropped the
     * connection, or a deadlock made the database roll back all of it while
     * Laravel still counts it as open. A transaction on another connection, as
     * with a dedicated audit database, is not affected.
     *
     * @param  array<string, int>  $levels  the transaction levels before the write
     */
    protected function undidOpenTransaction(Throwable $e, array $levels): bool
    {
        $now = $this->transactionLevels();

        foreach ($levels as $name => $level) {
            if (($now[$name] ?? 0) < $level) {
                return true;
            }
        }

        if (! $this->causedByConcurrencyError($e)) {
            return false;
        }

        /** @var string|null $connection */
        $connection = Config::get('chronicle.connection');

        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                $connection = $cause->getConnectionName();

                break;
            }
        }

        return DB::connection($connection)->transactionLevel() > 0;
    }

    /**
     * The account an event is about, null when there is none: a lockout, a
     * failed login on an unknown account, or a logout while nobody is signed
     * in, although Laravel's docblock for that one says otherwise.
     */
    protected function account(Login|Logout|Failed|Lockout|PasswordReset|Registered|Verified $event): mixed
    {
        return $event instanceof Lockout ? null : $event->user;
    }

    /**
     * Who did it. A login or logout is the act of the account itself, whoever
     * the guard still holds. A refused login is the act of a guest: whoever
     * typed the password did not prove to be the account. The other events are
     * also fired for an account by someone else, such as an administrator who
     * registers a colleague.
     */
    protected function actor(Login|Logout|Failed|Lockout|PasswordReset|Registered|Verified $event): mixed
    {
        return match (true) {
            $event instanceof Failed, $event instanceof Lockout => $this->guest(),
            $event instanceof Login, $event instanceof Logout => $event->user,
            default => Auth::user() ?? $event->user,
        };
    }

    protected function guest(): Reference
    {
        return new Reference('guest', 'guest');
    }

    /**
     * @return array<string, mixed>
     */
    protected function metadata(Login|Logout|Failed|Lockout|PasswordReset|Registered|Verified $event, Reference $subject): array
    {
        return match (true) {
            $event instanceof Login => ['guard' => $event->guard, 'remember' => (bool) $event->remember],
            $event instanceof Logout => ['guard' => $event->guard],
            $event instanceof Failed => [
                'guard' => $event->guard,
                ...$this->typed($subject, fn (string $field): mixed => $event->credentials[$field] ?? null),
            ],
            $event instanceof Lockout => $this->typed($subject, fn (string $field): mixed => $event->request->input($field)),
            default => [],
        };
    }

    /**
     * What was typed in the configured login fields. Anything but text or a
     * number is left out, and so is the key when nothing remains. Bytes that
     * are not valid UTF-8 are replaced: they cannot be written to the ledger,
     * and would keep the attempt out of it.
     *
     * Nothing is kept about a subject whose encryption key was erased: the
     * entry is written in clear text, and stays that way.
     *
     * @param  callable(string): mixed  $read
     * @return array{identifiers?: non-empty-array<string, string>}
     */
    protected function typed(Reference $subject, callable $read): array
    {
        $identifiers = [];

        foreach ($this->identifiers() as $field) {
            $value = $read($field);

            if (is_string($value) || is_int($value) || is_float($value)) {
                $identifiers[$field] = mb_substr(mb_scrub((string) $value, 'UTF-8'), 0, self::IDENTIFIER_MAX_LENGTH, 'UTF-8');
            }
        }

        return $identifiers === [] || $this->keyErased($subject) ? [] : ['identifiers' => $identifiers];
    }

    protected function keyErased(Reference $subject): bool
    {
        return Config::boolean('chronicle.encryption.enabled', false)
            && app(SubjectKeyManager::class)->stateFor($subject->type, $subject->id)->erased;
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
            if (! is_string($field) || $this->isSecret($field)) {
                throw new InvalidArgumentException(sprintf(
                    'Chronicle does not record the login field [%s] listed in chronicle.auth_events.identifiers. List fields that identify an account, such as email or username.',
                    is_string($field) ? $field : get_debug_type($field),
                ));
            }

            $fields[] = $field;
        }

        return $fields;
    }

    protected function isSecret(string $field): bool
    {
        $words = preg_split('/[^a-z]+/', strtolower((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', '_', $field)));

        return Str::contains($field, self::SECRETS, ignoreCase: true)
            || array_intersect($words ?: [], self::SECRET_WORDS) !== [];
    }
}
