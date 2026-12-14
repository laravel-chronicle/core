<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Contracts\SubjectBoundKeyEncryptionProvider;
use Chronicle\Encryption\LocalKeyEncryptionProvider;
use RuntimeException;

/**
 * Wraps like the local provider, prefixed with the subject, and records the
 * calls. A value without the prefix is a legacy one and unwraps as the local
 * provider would.
 */
final class RecordingSubjectBoundProvider implements SubjectBoundKeyEncryptionProvider
{
    /** @var list<array{string, string, string}> */
    public static array $calls = [];

    private const PREFIX = 'bound:';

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
        self::$calls[] = ['wrap', '', ''];

        return $this->inner->wrap($dek);
    }

    public function unwrap(string $wrapped): string
    {
        self::$calls[] = ['unwrap', '', ''];

        if (str_starts_with($wrapped, self::PREFIX)) {
            throw new RuntimeException('A subject-bound value needs its subject.');
        }

        return $this->inner->unwrap($wrapped);
    }

    public function wrapFor(string $dek, string $subjectType, string $subjectId): string
    {
        self::$calls[] = ['wrapFor', $subjectType, $subjectId];

        return self::PREFIX.base64_encode($subjectType."\0".$subjectId)
            .':'.$this->inner->wrap($dek);
    }

    public function unwrapFor(string $wrapped, string $subjectType, string $subjectId): string
    {
        self::$calls[] = ['unwrapFor', $subjectType, $subjectId];

        if (! str_starts_with($wrapped, self::PREFIX)) {
            return $this->inner->unwrap($wrapped);
        }

        [$subject, $inner] = explode(':', substr($wrapped, strlen(self::PREFIX)), 2);

        if (base64_decode($subject, true) !== $subjectType."\0".$subjectId) {
            throw new RuntimeException('The wrapped DEK is bound to another subject.');
        }

        return $this->inner->unwrap($inner);
    }

    public function kekId(): string
    {
        return $this->inner->kekId();
    }

    public static function reset(): void
    {
        self::$calls = [];
    }
}
