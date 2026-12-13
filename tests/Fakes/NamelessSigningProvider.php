<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Contracts\SigningProvider;

/**
 * A provider that ignores the key ID of its config.
 */
final class NamelessSigningProvider implements SigningProvider
{
    public function sign(string $payload): string
    {
        return $payload;
    }

    public function verify(string $payload, string $signature): bool
    {
        return $payload === $signature;
    }

    public function algorithm(): string
    {
        return 'fake';
    }

    public function keyId(): string
    {
        return 'none';
    }
}
