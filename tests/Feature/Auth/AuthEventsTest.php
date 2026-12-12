<?php

declare(strict_types=1);

use Chronicle\Auth\AuthEventRecorder;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Support\Reference;
use Chronicle\Tests\Fakes\AccountWithoutId;
use Chronicle\Tests\Fakes\FakeUser;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

beforeEach(function () {
    $this->useEloquentDriver();
    [$this->a, $this->b] = authUsers();
});

dataset('account events', [
    'password reset' => [PasswordReset::class, 'auth.password_reset'],
    'registration' => [Registered::class, 'auth.registered'],
    'email verification' => [Verified::class, 'auth.verified'],
]);

function signIn(string $email = 'a@example.com', bool $remember = false): bool
{
    return Auth::attempt(['email' => $email, 'password' => 'secret-pw'], $remember);
}

it('records nothing by default', function () {
    expect(config('chronicle.auth_events.enabled'))->toBeFalse()
        ->and(config('chronicle.auth_events.identifiers'))->toBe([])
        ->and(config('chronicle.auth_events.events'))->toBe(array_keys(AuthEventRecorder::ACTIONS))
        ->and(signIn())->toBeTrue()
        ->and(Entry::query()->count())->toBe(0);
});

it('records a login', function () {
    recordAuthEvents();

    expect(signIn(remember: true))->toBeTrue();

    $entry = Entry::query()->sole();

    expect($entry->action)->toBe('auth.login')
        ->and([$entry->actor_type, $entry->actor_id])->toBe([FakeUser::class, '1'])
        ->and([$entry->subject_type, $entry->subject_id])->toBe([FakeUser::class, '1'])
        ->and($entry->metadata)->toBeInAnyKeyOrder(['guard' => 'web', 'remember' => true]);
});

it('records a logout', function () {
    signIn();
    recordAuthEvents();

    Auth::logout();

    $entry = Entry::query()->sole();

    expect($entry->action)->toBe('auth.logout')
        ->and([$entry->actor_type, $entry->actor_id])->toBe([FakeUser::class, '1'])
        ->and([$entry->subject_type, $entry->subject_id])->toBe([FakeUser::class, '1'])
        ->and($entry->metadata)->toBe(['guard' => 'web']);
});

it('records nothing when a guest logs out', function () {
    recordAuthEvents();

    Auth::logout();

    expect(Entry::query()->count())->toBe(0);
});

it('records the account as the actor when nobody is signed in', function (string $event, string $action) {
    recordAuthEvents();

    event(new $event($this->b));

    $entry = Entry::query()->sole();

    expect($entry->action)->toBe($action)
        ->and([$entry->actor_type, $entry->actor_id])->toBe([FakeUser::class, '2'])
        ->and([$entry->subject_type, $entry->subject_id])->toBe([FakeUser::class, '2'])
        ->and($entry->metadata)->toBe([]);
})->with('account events');

it('records the signed-in user as the actor for another account', function (string $event, string $action) {
    signIn();
    recordAuthEvents();

    event(new $event($this->b));

    $entry = Entry::query()->sole();

    expect($entry->action)->toBe($action)
        ->and($entry->actor_id)->toBe('1')
        ->and($entry->subject_id)->toBe('2');
})->with('account events');

it('records the user who logged in as the actor, also while another is signed in', function () {
    signIn();
    recordAuthEvents();

    Auth::login($this->b);

    $entry = Entry::query()->sole();

    expect($entry->actor_id)->toBe('2')
        ->and($entry->subject_id)->toBe('2');
});

it('records only the listed events', function () {
    recordAuthEvents(['events' => [Logout::class]]);

    signIn();
    expect(Entry::query()->count())->toBe(0);

    Auth::logout();
    expect(Entry::query()->sole()->action)->toBe('auth.logout');
});

it('records every event when the events key is missing', function () {
    config(['chronicle.auth_events' => ['enabled' => true]]);

    expect(array_keys(app(AuthEventRecorder::class)->subscribe()))->toBe(array_keys(AuthEventRecorder::ACTIONS));
});

it('records an event that is listed twice once', function () {
    recordAuthEvents(['events' => [Login::class, Login::class]]);

    signIn();

    expect(Entry::query()->count())->toBe(1);
});

it('refuses an event it does not know', function (mixed $event, string $shown) {
    expect(fn () => recordAuthEvents(['events' => [Login::class, $event]]))
        ->toThrow(function (InvalidArgumentException $e) use ($shown) {
            expect($e->getMessage())->toContain($shown)->toContain('chronicle.auth_events.events')->toContain(Login::class);
        });
})->with([
    'a misspelled class' => ['Illuminate\Auth\Events\Logn', 'Illuminate\Auth\Events\Logn'],
    'not a class name' => [42, 'int'],
]);

it('refuses a secret as an identifier', function (mixed $field, string $shown) {
    expect(fn () => recordAuthEvents(['identifiers' => ['email', $field]]))
        ->toThrow(function (InvalidArgumentException $e) use ($shown) {
            expect($e->getMessage())->toContain($shown)->toContain('chronicle.auth_events.identifiers');
        });
})->with([
    ['password', 'password'],
    ['current_password', 'current_password'],
    ['Password', 'Password'],
    ['api_token', 'api_token'],
    ['client_secret', 'client_secret'],
    ['passwd', 'passwd'],
    ['passcode', 'passcode'],
    ['passphrase', 'passphrase'],
    ['user_pwd', 'user_pwd'],
    ['user_pass', 'user_pass'],
    ['pin', 'pin'],
    ['PIN', 'PIN'],
    ['pin_code', 'pin_code'],
    ['userPin', 'userPin'],
    ['otp', 'otp'],
    ['otp-code', 'otp-code'],
    ['otp1', 'otp1'],
    [42, 'int'],
]);

it('accepts an identifier that only looks like a secret', function (string $field) {
    recordAuthEvents(['identifiers' => [$field]]);

    event(new Lockout(Request::create('/login', 'POST', [$field => 'typed'])));

    expect(Entry::query()->sole()->metadata['identifiers'])->toBe([$field => 'typed']);
})->with(['shipping_id', 'spinCode', 'passport_number', 'hotpoint_id']);

it('records an account without an id property by its auth identifier', function () {
    recordAuthEvents();
    $account = new AccountWithoutId('ldap-7');

    event(new Login('web', $account, false));
    event(new Failed('web', $account, ['password' => 'wrong-pw']));

    [$login, $failed] = Entry::query()->orderBy('sequence')->get()->all();

    expect([$login->actor_type, $login->actor_id, $login->subject_type, $login->subject_id])
        ->toBe([AccountWithoutId::class, 'ldap-7', AccountWithoutId::class, 'ldap-7'])
        ->and([$failed->actor_id, $failed->subject_type, $failed->subject_id])
        ->toBe(['guest', AccountWithoutId::class, 'ldap-7']);
});

it('takes a reference as the actor and the subject', function () {
    Chronicle::record()->actor(new Reference('cli', 'worker'))->action('job.ran')->subject(new Reference('job', '7'))->commit();

    $entry = Entry::query()->sole();

    expect([$entry->actor_type, $entry->actor_id, $entry->subject_type, $entry->subject_id])->toBe(['cli', 'worker', 'job', '7']);
});

it('writes entries that verify', function () {
    recordAuthEvents();

    event(new Registered($this->a));
    event(new Verified($this->a));
    event(new PasswordReset($this->a));
    signIn();
    Auth::logout();

    expect(Entry::query()->orderBy('sequence')->pluck('action')->all())
        ->toBe(['auth.registered', 'auth.verified', 'auth.password_reset', 'auth.login', 'auth.logout']);

    $this->artisan('chronicle:verify')->assertSuccessful();
});
