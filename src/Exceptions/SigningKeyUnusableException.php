<?php

declare(strict_types=1);

namespace Chronicle\Exceptions;

use Chronicle\Contracts\SigningProvider;
use Throwable;

/**
 * Thrown when a key in chronicle.signing.keys is there but cannot verify,
 * such as one with an empty or broken public_key. What it signed cannot be
 * checked: verification fails, but the signature is not known to be invalid.
 */
final class SigningKeyUnusableException extends ChronicleException
{
    public function __construct(
        public readonly ?string $keyId,
        public readonly string $algorithm,
        Throwable $previous,
    ) {
        parent::__construct(
            sprintf('The signing key %s (%s) cannot be used: %s', $keyId ?? 'without a key ID', $algorithm, $previous->getMessage()),
            0,
            $previous,
        );
    }

    /**
     * Verify with the provider. A key that only fails on use, such as a PEM
     * openssl cannot read, throws this instead of whatever the provider threw.
     *
     * @throws self
     */
    public static function verifying(SigningProvider $provider, string $payload, string $signature): bool
    {
        try {
            return $provider->verify($payload, $signature);
        } catch (Throwable $e) {
            throw new self($provider->keyId(), $provider->algorithm(), $e);
        }
    }
}
