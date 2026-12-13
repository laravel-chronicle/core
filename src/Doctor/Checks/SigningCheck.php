<?php

declare(strict_types=1);

namespace Chronicle\Doctor\Checks;

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\DoctorCheck;
use Chronicle\Contracts\SigningProvider;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\LedgerSchema;
use Chronicle\Exceptions\UnknownSigningKeyException;
use Chronicle\Signing\ConfigKeyRing;
use Chronicle\Signing\KeyRing;
use Chronicle\Signing\LegacySigningConfigAdapter;
use Chronicle\Signing\SigningProviderFactory;
use Chronicle\Verification\VerifiesCheckpointSignature;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * Whether the active key signs what its public key accepts, the other keys
 * load, and the keys still accept the stored checkpoints they signed.
 *
 * Asks the key ring and not the SigningProvider binding, which hides why a key
 * cannot be loaded until something is signed.
 *
 * @internal
 */
final class SigningCheck implements DoctorCheck
{
    use VerifiesCheckpointSignature;

    /**
     * Signed to try the key. Not a checkpoint or an export, so a signature of
     * it proves nothing about a ledger.
     */
    protected const PAYLOAD = 'chronicle:doctor';

    /**
     * Keys that were reported, as "algorithm:id". Their checkpoints need no
     * failure of their own.
     *
     * @var list<string>
     */
    protected array $reported = [];

    public function __construct(
        protected readonly KeyRing $ring,
        protected readonly SigningProviderFactory $factory,
        protected readonly LedgerSchema $schema,
    ) {
        //
    }

    public function group(): string
    {
        return 'Signing';
    }

    public function run(): iterable
    {
        yield from $this->activeKey();
        yield from $this->otherKeys();
        yield from $this->checkpointKeys();
    }

    /**
     * @return iterable<DoctorResult>
     */
    protected function activeKey(): iterable
    {
        $id = $this->activeId();

        try {
            $provider = $this->ring->active();
        } catch (Throwable $e) {
            yield DoctorResult::failure(
                'The active key'.($id === '' ? '' : " $id")." can't be loaded: ".$e->getMessage(),
                // A new pair under this ID would leave its checkpoints unverifiable.
                ($this->hasCheckpoints($id)
                    ? 'Put back the keys its checkpoints were signed with, in .env or in chronicle.signing.keys.'
                    : 'Set its keys in .env or in chronicle.signing.keys. chronicle:key:generate makes a pair.')
                    .' If the config is cached, cache it again.',
            );

            return;
        }

        if (! $this->ring instanceof ConfigKeyRing) {
            $id = (string) $provider->keyId();
        }

        $mismatch = $this->mismatch($id, $provider);

        if ($mismatch !== null) {
            yield $mismatch;
        }

        try {
            $signature = $provider->sign(self::PAYLOAD);
        } catch (Throwable $e) {
            yield DoctorResult::failure(
                "The active key $id can't sign: ".$e->getMessage(),
                'Give it a private key, or make a key that has one the active key.',
            );

            return;
        }

        try {
            $accepted = $provider->verify(self::PAYLOAD, $signature);
        } catch (Throwable $e) {
            yield DoctorResult::failure(
                "The signature of $id can't be verified: ".$e->getMessage(),
                'Set the public key that belongs to its private key.',
            );

            return;
        }

        if (! $accepted) {
            yield DoctorResult::failure(
                "The public key of $id does not belong to its private key",
                'Set the public key that chronicle:key:generate printed with the private key.',
            );

            return;
        }

        if ($mismatch === null) {
            yield DoctorResult::ok("$id signs, and its public key accepts the signature");
        }
    }

    /**
     * @return iterable<DoctorResult>
     */
    protected function otherKeys(): iterable
    {
        // Only Chronicle's own key ring has its keys in the config.
        if (! $this->ring instanceof ConfigKeyRing) {
            try {
                $this->ring->all();
            } catch (Throwable $e) {
                yield DoctorResult::failure("The keys of the key ring can't be loaded: ".$e->getMessage());
            }

            return;
        }

        $active = $this->activeId();

        foreach ($this->configuredKeys() as $id => $config) {
            $id = (string) $id;

            if ($id === $active) {
                continue;
            }

            try {
                $provider = $this->factory->make($id, $config);
            } catch (Throwable $e) {
                $this->reported[] = $this->configuredAlgorithm($id).":$id";

                yield DoctorResult::failure(
                    "The key $id can't be loaded: ".$e->getMessage(),
                    'A retired key still needs its provider, algorithm and public_key.',
                );

                continue;
            }

            $mismatch = $this->mismatch($id, $provider);

            if ($mismatch !== null) {
                yield $mismatch;
            }
        }
    }

    /**
     * @return iterable<DoctorResult>
     */
    protected function checkpointKeys(): iterable
    {
        if (! $this->schema->isComplete()) {
            yield DoctorResult::skipped('The keys of stored checkpoints: not checked, because of the database failure');

            return;
        }

        $keys = Checkpoint::query()->toBase()
            ->select(['algorithm', 'key_id'])
            ->selectRaw('count(*) as checkpoints')
            ->groupBy('algorithm', 'key_id')
            ->orderBy('algorithm')
            ->orderBy('key_id')
            ->get();

        /** @var object{algorithm: string, key_id: string|null, checkpoints: int|string} $key */
        foreach ($keys as $key) {
            if (in_array("$key->algorithm:$key->key_id", $this->reported, true)) {
                continue;
            }

            try {
                $this->ring->resolve($key->algorithm, $key->key_id);
            } catch (UnknownSigningKeyException) {
                $count = (int) $key->checkpoints;

                yield DoctorResult::failure(
                    ($count === 1 ? '1 checkpoint was' : "$count checkpoints were")
                        .' signed with '.($key->key_id ?? 'a key without an ID')." ($key->algorithm), which is not in chronicle.signing.keys",
                    'Add the key back with its public_key. Its private key is not needed.',
                );

                continue;
            } catch (Throwable) {
                // It is there and cannot be loaded, which is reported above.
                continue;
            }

            $problem = $this->storedSignatureProblem($key->algorithm, (string) $key->key_id);

            if ($problem !== null) {
                yield $problem;
            }
        }
    }

    /**
     * Whether the key still accepts what was signed under its ID. A new pair
     * under an ID that was used before signs and verifies like any other, and
     * the checkpoints of the old one can no longer be verified.
     *
     * Tries the oldest and the newest checkpoint, as both pairs can have made some.
     */
    protected function storedSignatureProblem(string $algorithm, string $keyId): ?DoctorResult
    {
        foreach (['asc', 'desc'] as $direction) {
            $checkpoint = Checkpoint::query()
                ->where('algorithm', $algorithm)
                ->where('key_id', $keyId)
                ->orderBy('created_at', $direction)
                ->orderBy('id', $direction)
                ->firstOrFail();

            $failure = $this->checkpointSignatureFailure($checkpoint, $this->ring, $unusable);

            if ($unusable !== null) {
                return DoctorResult::failure(
                    "The signature of a stored checkpoint can't be verified with $keyId: ".$unusable->getPrevious()?->getMessage(),
                    "Check the public_key of $keyId. A PEM needs real line breaks.",
                );
            }

            if ($failure !== null) {
                return DoctorResult::failure(
                    "$keyId does not accept the signature of a stored checkpoint",
                    'If its keys were replaced, put the old ones back and give the new pair an ID of its own. If not, run chronicle:verify.',
                );
            }
        }

        return null;
    }

    protected function hasCheckpoints(string $keyId): bool
    {
        return $this->schema->isComplete() && Checkpoint::query()->where('key_id', $keyId)->exists();
    }

    /**
     * A key that signs under another ID or algorithm than its config says
     * cannot be found again to verify what it signed.
     */
    protected function mismatch(string $id, SigningProvider $provider): ?DoctorResult
    {
        if (! $this->ring instanceof ConfigKeyRing) {
            return null;
        }

        $configured = $this->configuredAlgorithm($id);
        $actual = $provider->algorithm();
        $keyId = $provider->keyId();

        if ($keyId !== $id) {
            $this->reported[] = "$actual:$keyId";

            return DoctorResult::failure(
                "The provider of $id gives ".($keyId ?? 'nothing').' as its key ID',
                'Let its keyId() return the key_id of the config it gets.',
            );
        }

        if ($configured === $actual) {
            return null;
        }

        $this->reported[] = "$actual:$id";

        return DoctorResult::failure(
            "$id signs with $actual, but chronicle.signing.keys says ".($configured === '' ? 'nothing' : $configured),
            "Set its algorithm to $actual.",
        );
    }

    protected function activeId(): string
    {
        $active = $this->signingConfig()['active'] ?? null;

        return $this->ring instanceof ConfigKeyRing && is_scalar($active) ? (string) $active : '';
    }

    protected function configuredAlgorithm(string $id): string
    {
        $algorithm = $this->configuredKeys()[$id]['algorithm'] ?? null;

        return is_string($algorithm) ? $algorithm : '';
    }

    /**
     * @return array<array-key, array<string, mixed>>
     */
    protected function configuredKeys(): array
    {
        /** @var array<array-key, array<string, mixed>> $keys */
        $keys = array_map(fn (mixed $key): array => (array) $key, (array) ($this->signingConfig()['keys'] ?? []));

        return $keys;
    }

    /**
     * @return array<string, mixed>
     */
    protected function signingConfig(): array
    {
        /** @var array<string, mixed> $config */
        $config = Config::array('chronicle.signing', []);

        return LegacySigningConfigAdapter::isLegacy($config) ? LegacySigningConfigAdapter::adapt($config) : $config;
    }
}
