<?php

declare(strict_types=1);

namespace Chronicle\Doctor\Checks;

use Chronicle\Contracts\DoctorCheck;
use Chronicle\Contracts\KeyEncryptionProvider;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\LedgerSchema;
use Chronicle\Encryption\KeyEncryptionManager;
use Chronicle\Encryption\SubjectKey;
use Chronicle\Encryption\SubjectKeyWrapping;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * Whether the encryption key works and opens the subject keys stored with it.
 * Also after encryption was turned off: what was encrypted still needs it.
 *
 * @internal
 */
final readonly class EncryptionCheck implements DoctorCheck
{
    protected const FIX = 'Set CHRONICLE_ENCRYPTION_KEY, or check chronicle.encryption.kek.';

    public function __construct(
        protected KeyEncryptionManager $manager,
        protected LedgerSchema $schema,
    ) {
        //
    }

    public function group(): string
    {
        return 'Encryption';
    }

    public function run(): iterable
    {
        $enabled = Config::boolean('chronicle.encryption.enabled', false);
        $complete = $this->schema->isComplete();
        $keyIds = $complete ? $this->storedKeyIds() : [];

        if ($enabled || $keyIds !== []) {
            $results = $this->checkKey($enabled, $keyIds);
        } else {
            $results = $complete ? [DoctorResult::skipped('Off')] : [];
        }

        if (! $complete) {
            $results[] = DoctorResult::skipped('The stored subject keys: not checked, because of the database failure');
        }

        return $results;
    }

    /**
     * @param  list<string>  $keyIds
     * @return list<DoctorResult>
     */
    protected function checkKey(bool $enabled, array $keyIds): array
    {
        try {
            $provider = $this->manager->provider();
        } catch (Throwable $e) {
            return [DoctorResult::failure("The encryption key can't be loaded: ".$e->getMessage(), self::FIX)];
        }

        $problem = $enabled ? $this->roundTripProblem($provider) : null;

        if ($problem !== null) {
            return [DoctorResult::failure("The encryption key can't encrypt and decrypt: $problem", self::FIX)];
        }

        $results = [];

        foreach ($keyIds as $keyId) {
            try {
                foreach ($this->keysToTry($keyId) as $key) {
                    SubjectKeyWrapping::unwrap($provider, (string) $key->wrapped_dek, $key->subject_type, $key->subject_id);
                }
            } catch (Throwable $e) {
                $results[] = DoctorResult::failure(
                    "The key can't open a stored subject key (key ID $keyId): ".$e->getMessage(),
                    'Put back the key it was stored with, and keep the current one too: newer subject keys may need it. To change the key, run chronicle:encryption:rotate-kek with the old one.',
                );
            }
        }

        return $results === [] ? [DoctorResult::ok(match (true) {
            ! $enabled => 'Off, and the key still opens the stored subject keys',
            $keyIds === [] => 'The key works',
            default => 'The key works, and opens the stored subject keys',
        })] : $results;
    }

    protected function roundTripProblem(KeyEncryptionProvider $provider): ?string
    {
        $key = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);

        try {
            $wrapped = SubjectKeyWrapping::wrap($provider, $key, 'chronicle:doctor', 'round-trip');

            return hash_equals($key, SubjectKeyWrapping::unwrap($provider, $wrapped, 'chronicle:doctor', 'round-trip'))
                ? null
                : 'what it decrypted is not what it encrypted';
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    /**
     * @return list<string>
     */
    protected function storedKeyIds(): array
    {
        $ids = $this->activeKeys()->distinct()->orderBy('kek_id')->pluck('kek_id');

        return array_values(array_filter($ids->all(), is_string(...)));
    }

    /**
     * The oldest and the newest one. After the key was replaced under the same
     * ID, the subject keys stored since then need the new key and the others
     * the old one.
     *
     * @return list<SubjectKey>
     */
    protected function keysToTry(string $keyId): array
    {
        $keys = [];

        foreach (['asc', 'desc'] as $direction) {
            $key = $this->activeKeys()
                ->where('kek_id', $keyId)
                ->orderBy('created_at', $direction)
                ->orderBy('id', $direction)
                ->firstOrFail();
            $keys[$key->id] = $key;
        }

        return array_values($keys);
    }

    /**
     * The keys of subjects that were not erased.
     *
     * @return Builder<SubjectKey>
     */
    protected function activeKeys(): Builder
    {
        return SubjectKey::query()->where('status', 'active')->whereNotNull('wrapped_dek');
    }
}
