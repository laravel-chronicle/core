<?php

declare(strict_types=1);

namespace Chronicle\Contracts;

/**
 * A KEK provider that binds each wrapped DEK to its subject, for example as a
 * KMS encryption context. Optional: providers that do not implement it are
 * called through wrap() and unwrap() as before.
 *
 * The subject values are the ones stored in the subject key row. A value
 * produced by wrapFor() must be unwrapped with the same values.
 */
interface SubjectBoundKeyEncryptionProvider extends KeyEncryptionProvider
{
    /**
     * Encrypt a raw DEK under the KEK, bound to the subject. Mark `$dek`
     * `#[\SensitiveParameter]` in the implementation, as for wrap().
     */
    public function wrapFor(#[\SensitiveParameter] string $dek, string $subjectType, string $subjectId): string;

    /** Decrypt a wrapped DEK, bound to the subject. Throws on tamper/wrong KEK/wrong subject. */
    public function unwrapFor(string $wrapped, string $subjectType, string $subjectId): string;
}
