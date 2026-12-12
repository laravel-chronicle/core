<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Contracts\KeyEncryptionProvider;
use RuntimeException;

final class DeniedKeyEncryption implements KeyEncryptionProvider
{
    public function wrap(string $dek): string
    {
        throw new RuntimeException('AccessDenied');
    }

    public function unwrap(string $wrapped): string
    {
        throw new RuntimeException('AccessDenied');
    }

    public function kekId(): string
    {
        return 'fake';
    }
}
