<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;

/**
 * User provider over a fixed list of users, so the auth tests need no users
 * table: creating one ends the test's transaction on MySQL. Passwords are
 * compared as they are.
 */
final class InMemoryUserProvider implements UserProvider
{
    /**
     * @param  list<FakeUser>  $users
     */
    public function __construct(
        protected array $users,
    ) {
        //
    }

    public function retrieveById($identifier): ?Authenticatable
    {
        return $this->firstWhere('id', $identifier);
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token): ?Authenticatable
    {
        return null;
    }

    public function updateRememberToken(Authenticatable $user, #[\SensitiveParameter] $token): void
    {
        $user->setRememberToken($token);
    }

    /**
     * @param  array<array-key, mixed>  $credentials
     */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        return $this->firstWhere('email', $credentials['email'] ?? null);
    }

    /**
     * @param  array<array-key, mixed>  $credentials
     */
    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials): bool
    {
        return $user->getAuthPassword() === ($credentials['password'] ?? null);
    }

    /**
     * @param  array<array-key, mixed>  $credentials
     */
    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void
    {
        //
    }

    protected function firstWhere(string $attribute, mixed $value): ?FakeUser
    {
        foreach ($this->users as $user) {
            if ($value !== null && $user->getAttribute($attribute) === $value) {
                return $user;
            }
        }

        return null;
    }
}
