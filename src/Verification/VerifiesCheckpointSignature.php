<?php

declare(strict_types=1);

namespace Chronicle\Verification;

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Contracts\SigningProvider;
use Chronicle\Exceptions\SigningKeyUnusableException;
use Chronicle\Exceptions\UnknownSigningKeyException;
use Chronicle\Signing\KeyRing;
use Chronicle\Streams\StreamName;
use JsonException;

/**
 * Single source of truth for verifying a checkpoint's signature: resolve the
 * key via the ring, verify the v1.11 metadata-bound payload, and fall back to
 * the legacy bare-chain-hash format so pre-1.11 checkpoints still verify.
 *
 * Returns null when valid, otherwise the VerificationFailure value describing
 * why (UnknownKey when the key is not in the ring, KeyUnusable when it is but
 * cannot verify, CheckpointSignatureInvalid when the signature does not verify).
 */
trait VerifiesCheckpointSignature
{
    /**
     * @param-out SigningKeyUnusableException|null  $unusable  for KeyUnusable, which key it is and why
     *
     * @throws JsonException
     */
    protected function checkpointSignatureFailure(Checkpoint $checkpoint, KeyRing $keyRing, ?SigningKeyUnusableException &$unusable = null): ?string
    {
        $unusable = null;

        try {
            $provider = $keyRing->resolve($checkpoint->algorithm, $checkpoint->key_id);

            return $this->checkpointSignatureValid($checkpoint, $provider)
                ? null
                : VerificationFailure::CheckpointSignatureInvalid->value;
        } catch (UnknownSigningKeyException) {
            return VerificationFailure::UnknownKey->value;
        } catch (SigningKeyUnusableException $e) {
            $unusable = $e;

            return VerificationFailure::KeyUnusable->value;
        }
    }

    /**
     * @throws SigningKeyUnusableException
     * @throws JsonException
     */
    private function checkpointSignatureValid(Checkpoint $checkpoint, SigningProvider $provider): bool
    {

        $signaturePayload = CheckpointCreator::signaturePayload(
            id: $checkpoint->id,
            chainHash: $checkpoint->chain_hash,
            algorithm: $checkpoint->algorithm,
            keyId: $checkpoint->key_id,
            createdAt: $checkpoint->created_at->getTimestamp(),
            stream: $checkpoint->stream ?? StreamName::DEFAULT,
        );

        // Legacy checkpoints (pre-metadata-signing) signed only the bare chain
        // hash. Streams came later, so only the default stream can have one.
        return SigningKeyUnusableException::verifying($provider, $signaturePayload, $checkpoint->signature)
            || (StreamName::isDefault($checkpoint->stream ?? StreamName::DEFAULT)
                && SigningKeyUnusableException::verifying($provider, $checkpoint->chain_hash, $checkpoint->signature));
    }
}
