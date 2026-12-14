<?php

declare(strict_types=1);

namespace Chronicle\Encryption;

use Chronicle\Contracts\KeyEncryptionProvider;
use Chronicle\Contracts\SubjectBoundKeyEncryptionProvider;

/**
 * Wraps and unwraps a DEK through a KEK provider, binding it to its subject
 * when the provider supports that.
 *
 * @internal
 */
final class SubjectKeyWrapping
{
    public static function wrap(KeyEncryptionProvider $provider, #[\SensitiveParameter] string $dek, string $subjectType, string $subjectId): string
    {
        return $provider instanceof SubjectBoundKeyEncryptionProvider
            ? $provider->wrapFor($dek, $subjectType, $subjectId)
            : $provider->wrap($dek);
    }

    public static function unwrap(KeyEncryptionProvider $provider, string $wrapped, string $subjectType, string $subjectId): string
    {
        return $provider instanceof SubjectBoundKeyEncryptionProvider
            ? $provider->unwrapFor($wrapped, $subjectType, $subjectId)
            : $provider->unwrap($wrapped);
    }
}
