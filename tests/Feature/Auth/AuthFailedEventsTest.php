<?php

declare(strict_types=1);

use Chronicle\Context\RequestContextResolver;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Tests\Fakes\FakeUser;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->useEloquentDriver();
    authUsers();
});

/**
 * Fail a login, or lock it out, with these login fields.
 *
 * @param  array<string, mixed>  $fields
 */
function refuseLogin(string $how, array $fields): void
{
    if ($how === 'lockout') {
        event(new Lockout(Request::create('/login', 'POST', $fields)));

        return;
    }

    expect(Auth::attempt($fields))->toBeFalse();
}

dataset('refused logins', ['failed', 'lockout']);

it('records a failed login on a known account', function () {
    recordAuthEvents();

    refuseLogin('failed', ['email' => 'a@example.com', 'password' => 'wrong-pw']);

    $entry = Entry::query()->sole();

    expect($entry->action)->toBe('auth.failed')
        ->and([$entry->actor_type, $entry->actor_id])->toBe(['guest', 'guest'])
        ->and([$entry->subject_type, $entry->subject_id])->toBe([FakeUser::class, '1'])
        ->and($entry->metadata)->toBe(['guard' => 'web']);
});

it('records a failed login on an unknown account', function () {
    recordAuthEvents();

    refuseLogin('failed', ['email' => 'nobody@example.com', 'password' => 'wrong-pw']);

    $entry = Entry::query()->sole();

    expect($entry->action)->toBe('auth.failed')
        ->and([$entry->actor_type, $entry->actor_id])->toBe(['guest', 'guest'])
        ->and([$entry->subject_type, $entry->subject_id])->toBe(['guest', 'guest'])
        ->and($entry->metadata)->toBe(['guard' => 'web']);
});

it('records a lockout', function () {
    recordAuthEvents();

    refuseLogin('lockout', ['email' => 'a@example.com', 'password' => 'wrong-pw']);

    $entry = Entry::query()->sole();

    expect($entry->action)->toBe('auth.lockout')
        ->and([$entry->actor_type, $entry->actor_id])->toBe(['guest', 'guest'])
        ->and([$entry->subject_type, $entry->subject_id])->toBe(['guest', 'guest'])
        ->and($entry->metadata)->toBe([]);
});

it('keeps what was typed out of the entry by default', function (string $how) {
    recordAuthEvents();

    refuseLogin($how, ['email' => 'a@example.com', 'password' => 'wrong-pw']);

    $row = json_encode(DB::table('chronicle_entries')->sole(), JSON_THROW_ON_ERROR);

    expect($row)->not->toContain('a@example.com')
        ->not->toContain('wrong-pw');
})->with('refused logins');

it('records the configured identifiers, and nothing else that was typed', function (string $how) {
    recordAuthEvents(['identifiers' => ['email', 'branch']]);

    refuseLogin($how, ['email' => 'nobody@example.com', 'branch' => 7, 'pin' => 'typed-pin', 'password' => 'wrong-pw']);

    $row = json_encode(DB::table('chronicle_entries')->sole(), JSON_THROW_ON_ERROR);

    expect(Entry::query()->sole()->metadata['identifiers'])->toBeInAnyKeyOrder(['email' => 'nobody@example.com', 'branch' => '7'])
        ->and($row)->not->toContain('wrong-pw')
        ->not->toContain('typed-pin');
})->with('refused logins');

it('leaves out an identifier that is not text or a number', function (string $how) {
    recordAuthEvents(['identifiers' => ['email', 'username']]);

    refuseLogin($how, ['email' => ['nobody@example.com'], 'password' => 'wrong-pw']);

    expect(Entry::query()->sole()->metadata)->not->toHaveKey('identifiers');
})->with('refused logins');

it('cuts an identifier to 255 characters', function (string $how) {
    recordAuthEvents(['identifiers' => ['email']]);

    refuseLogin($how, ['email' => str_repeat('é', 300), 'password' => 'wrong-pw']);

    expect(Entry::query()->sole()->metadata['identifiers'])->toBe(['email' => str_repeat('é', 255)]);
})->with('refused logins');

it('records an identifier with invalid UTF-8', function (string $how) {
    recordAuthEvents(['identifiers' => ['email']]);

    refuseLogin($how, ['email' => "a\xff@example.com", 'password' => 'wrong-pw']);

    expect(Entry::query()->sole()->metadata['identifiers'])->toBe(['email' => 'a?@example.com']);
})->with('refused logins');

it('attaches the request context when its resolver is on', function (string $how) {
    Chronicle::extendEntry(new class(Request::create('/login', 'POST')) extends RequestContextResolver
    {
        protected function isRunningInConsole(): bool
        {
            return false;
        }
    });
    recordAuthEvents();

    refuseLogin($how, ['email' => 'a@example.com', 'password' => 'wrong-pw']);

    expect(Entry::query()->sole()->context['request']['ip_address'])->toBe('127.0.0.1');
})->with('refused logins');

it('writes entries that verify with encryption on', function () {
    config([
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.kek.key' => base64_encode(str_repeat('k', 32)),
    ]);
    recordAuthEvents(['identifiers' => ['email']]);

    refuseLogin('failed', ['email' => 'a@example.com', 'password' => 'wrong-pw']);
    refuseLogin('failed', ['email' => 'nobody@example.com', 'password' => 'wrong-pw']);
    refuseLogin('lockout', ['email' => 'nobody@example.com', 'password' => 'wrong-pw']);

    $rows = json_encode(DB::table('chronicle_entries')->get(), JSON_THROW_ON_ERROR);

    expect(Entry::query()->count())->toBe(3)
        ->and($rows)->not->toContain('@example.com');

    $this->artisan('chronicle:verify')->assertSuccessful();
});

it('leaves the identifiers out when the key of the subject was erased', function (string $email, string $type, string $id) {
    config([
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.kek.key' => base64_encode(str_repeat('k', 32)),
    ]);
    recordAuthEvents(['identifiers' => ['email']]);

    // Nothing encrypts entries about an erased subject anymore.
    Chronicle::eraseSubject($type, $id);

    refuseLogin('failed', ['email' => $email, 'password' => 'wrong-pw']);

    $entry = Entry::query()->where('action', 'auth.failed')->sole();
    $row = json_encode(DB::table('chronicle_entries')->where('id', $entry->id)->sole(), JSON_THROW_ON_ERROR);

    expect($entry->metadata)->toBe(['guard' => 'web'])
        ->and($row)->not->toContain($email);
})->with([
    'the guest' => ['nobody@example.com', 'guest', 'guest'],
    'an account' => ['a@example.com', FakeUser::class, '1'],
]);
