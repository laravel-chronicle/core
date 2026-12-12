<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Contracts\KeyEncryptionProvider;

final class ForgetfulKeyEncryption implements KeyEncryptionProvider
{
    public function wrap(string $dek): string
    {
        return 'x';
    }

    public function unwrap(string $wrapped): string
    {
        return 'y';
    }

    public function kekId(): string
    {
        return 'fake';
    }
}
