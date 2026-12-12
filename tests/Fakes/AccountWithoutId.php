<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * An account that is not a model and has no public `id`, as a custom user
 * provider can return.
 */
final class AccountWithoutId implements Authenticatable
{
    public function __construct(private readonly mixed $identifier) {}

    public function getAuthIdentifierName(): string
    {
        return 'uid';
    }

    public function getAuthIdentifier(): mixed
    {
        return $this->identifier;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): string
    {
        return '';
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return '';
    }
}
