<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Contracts\KeyEncryptionProvider;
use Chronicle\Encryption\LocalKeyEncryptionProvider;
use Closure;

/**
 * Local KEK provider that runs a test hook once, just before its next wrap().
 */
final class HookedKeyEncryption implements KeyEncryptionProvider
{
    public static ?Closure $beforeWrap = null;

    private LocalKeyEncryptionProvider $inner;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config)
    {
        $this->inner = new LocalKeyEncryptionProvider($config);
    }

    public function wrap(string $dek): string
    {
        $hook = self::$beforeWrap;
        self::$beforeWrap = null;

        if ($hook !== null) {
            $hook();
        }

        return $this->inner->wrap($dek);
    }

    public function unwrap(string $wrapped): string
    {
        return $this->inner->unwrap($wrapped);
    }

    public function kekId(): string
    {
        return $this->inner->kekId();
    }
}
