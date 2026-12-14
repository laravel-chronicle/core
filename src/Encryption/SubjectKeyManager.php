<?php

declare(strict_types=1);

namespace Chronicle\Encryption;

use Chronicle\Exceptions\EncryptionException;
use Chronicle\Support\MorphTypes;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Owns the per-subject DEK lifecycle: get-or-create (wrap + persist),
 * unwrap + process-local cache, and destroy (the GDPR erasure primitive).
 *
 * The plaintext DEK cache is process-local only - never persisted, logged,
 * or shared across requests.
 */
final class SubjectKeyManager
{
    /**
     * Process-local plaintext DEK cache, keyed by subject reference. Each DEK
     * is kept with the wrapped DEK it came from, so a replaced key row is
     * noticed.
     *
     * @var array<string, array{dek: string, wrapped: string}>
     */
    protected array $cache = [];

    /**
     * Bumped per subject on destroy, so a DEK whose caching is still waiting
     * for its transaction to commit is not cached after the subject's erasure.
     *
     * @var array<string, int>
     */
    protected array $generations = [];

    public function __construct(
        protected readonly KeyEncryptionManager $kek,
    ) {
        //
    }

    /**
     * Return the plaintext DEK for a subject, creating + wrapping + persisting
     * one on first use. Throws if the subject has been erased.
     *
     * @throws Exception
     */
    public function getOrCreate(string $subjectType, string $subjectId): string
    {
        $cacheKey = $this->cacheKey($subjectType, $subjectId);
        $cached = $this->cached($cacheKey, $subjectType, $subjectId);

        if ($cached !== null) {
            return $cached;
        }

        $row = $this->find($subjectType, $subjectId);

        if ($row !== null) {
            return $this->remember($cacheKey, $this->unwrapRow($row, $subjectType, $subjectId), (string) $row->wrapped_dek);
        }

        $provider = $this->kek->provider();
        $dek = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);

        $attributes = [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'wrapped_dek' => SubjectKeyWrapping::wrap($provider, $dek, $subjectType, $subjectId),
            'kek_id' => $provider->kekId(),
            'status' => 'active',
            'created_at' => now(),
        ];

        try {
            // In a savepoint of its own: on PostgreSQL the failed insert would
            // otherwise end the transaction of the entry.
            (new SubjectKey)->getConnection()->transaction(function () use ($attributes): void {
                $created = SubjectKey::create($attributes);

                // The database can store another value than the one given (it
                // trims trailing spaces, or truncates). The wrap is bound to
                // the given value and later reads use the stored one, so
                // refuse the key and roll the insert back.
                $stored = SubjectKey::query()->whereKey($created->getKey())->first();

                if ($stored === null
                    || $stored->subject_type !== $attributes['subject_type']
                    || $stored->subject_id !== $attributes['subject_id']) {
                    throw EncryptionException::subjectStoredDifferently();
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            // Another writer created the subject's key since the look-up above.
            // There is one key per subject, so use theirs. The locking read sees
            // it also under MySQL's REPEATABLE READ, where a plain one would not.
            $row = $this->find($subjectType, $subjectId, lock: true);

            if ($row === null) {
                throw $e;
            }

            return $this->remember($cacheKey, $this->unwrapRow($row, $subjectType, $subjectId), (string) $row->wrapped_dek);
        }

        return $this->remember($cacheKey, $dek, $attributes['wrapped_dek']);
    }

    /**
     * The plaintext DEK in a key row. Throws if the subject has been erased.
     *
     * @throws Exception
     */
    protected function unwrapRow(SubjectKey $row, string $subjectType, string $subjectId): string
    {
        // Capture into a local so the null-narrowing survives the provider()
        // method call below (PHPStan re-widens magic-property re-reads to
        // string|null otherwise).
        $wrapped = $row->wrapped_dek;

        if ($row->isErased() || $wrapped === null) {
            throw EncryptionException::subjectErased($subjectType, $subjectId);
        }

        return SubjectKeyWrapping::unwrap(
            $this->kek->provider(),
            $wrapped,
            (string) $row->subject_type,
            (string) $row->subject_id,
        );
    }

    /**
     * Read-only DEK lookup for the decrypt-on-read path. Never creates a key:
     * returns an active state (unwrapping + caching the DEK), an erased
     * tombstone state, or a missing state. An erased subject yields erased,
     * never a fresh DEK.
     */
    public function stateFor(string $subjectType, string $subjectId): SubjectKeyState
    {
        $cacheKey = $this->cacheKey($subjectType, $subjectId);
        $cached = $this->cached($cacheKey, $subjectType, $subjectId);

        if ($cached !== null) {
            return SubjectKeyState::active($cached);
        }

        $row = $this->find($subjectType, $subjectId);

        if ($row === null) {
            return SubjectKeyState::missing();
        }

        $wrapped = $row->wrapped_dek;

        if ($row->isErased() || $wrapped === null) {
            return SubjectKeyState::erased($row->erased_at?->toIso8601String());
        }

        return SubjectKeyState::active(
            $this->remember($cacheKey, SubjectKeyWrapping::unwrap(
                $this->kek->provider(),
                $wrapped,
                (string) $row->subject_type,
                (string) $row->subject_id,
            ), $wrapped),
        );
    }

    /**
     * Erase a subject: destroy the wrapped DEK, tombstone the row, and purge
     * the cached plaintext DEK. Idempotent. Erased subjects stay erased - a
     * tombstone is written even for a never-seen subject. A subject with keys
     * under both its class name and its morph alias loses all of them.
     */
    public function destroy(string $subjectType, string $subjectId): void
    {
        foreach (MorphTypes::variants($subjectType) as $type) {
            $this->forget($this->cacheKey($type, $subjectId));
        }

        $rows = $this->rows($subjectType, $subjectId);

        if ($rows->isEmpty()) {
            SubjectKey::create([
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'wrapped_dek' => null,
                'kek_id' => $this->kek->provider()->kekId(),
                'status' => 'erased',
                'created_at' => now(),
                'erased_at' => now(),
            ]);

            return;
        }

        foreach ($rows as $row) {
            if ($row->isErased()) {
                continue;
            }

            $row->wrapped_dek = null;
            $row->status = 'erased';
            $row->erased_at = now();
            $row->save();
        }
    }

    /**
     * The cached DEK, if the subject's key row is still active and still holds
     * the wrapped DEK it was unwrapped from.
     *
     * Another process may have erased the subject, or the row may be gone or
     * replaced, since the DEK was cached, so a cache hit still reads the row.
     * It only saves the unwrap. Any other row drops the cached DEK.
     */
    protected function cached(string $cacheKey, string $subjectType, string $subjectId): ?string
    {
        if (! isset($this->cache[$cacheKey])) {
            return null;
        }

        $row = $this->find($subjectType, $subjectId);

        $cached = $this->cache[$cacheKey];
        $wrapped = $row?->wrapped_dek;

        if ($row !== null && ! $row->isErased() && $wrapped !== null && hash_equals($cached['wrapped'], $wrapped)) {
            return $cached['dek'];
        }

        $this->forget($cacheKey);

        return null;
    }

    /**
     * Drop a cached DEK, and keep a pending after-commit remember() from
     * caching it again.
     */
    protected function forget(string $cacheKey): void
    {
        unset($this->cache[$cacheKey]);
        $this->generations[$cacheKey] = ($this->generations[$cacheKey] ?? 0) + 1;
    }

    /**
     * Cache a DEK once the transaction it was read or created in commits.
     *
     * Inside a transaction the key row may be rolled back with it; a DEK
     * cached before that would outlive its row, and entries encrypted with
     * it later could never be decrypted. Outside a transaction it is cached
     * straight away. A subject destroyed before the commit is not cached.
     */
    protected function remember(string $cacheKey, #[\SensitiveParameter] string $dek, string $wrapped): string
    {
        $generation = $this->generations[$cacheKey] ?? 0;

        (new SubjectKey)->getConnection()->afterCommit(function () use ($cacheKey, $dek, $wrapped, $generation) {
            if (($this->generations[$cacheKey] ?? 0) === $generation) {
                $this->cache[$cacheKey] = ['dek' => $dek, 'wrapped' => $wrapped];
            }
        });

        return $dek;
    }

    /**
     * The subject's key row. A subject recorded under both its class name and
     * its morph alias shares one key: an erased row wins, so a subject erased
     * under one name reads as erased under the other; otherwise the row under
     * the exact type, then the one under the other name.
     */
    protected function find(string $subjectType, string $subjectId, bool $lock = false): ?SubjectKey
    {
        $rows = $this->rows($subjectType, $subjectId, $lock);

        return $rows->first(fn (SubjectKey $row) => $row->isErased())
            ?? $rows->firstWhere('subject_type', $subjectType)
            ?? $rows->first();
    }

    /**
     * The subject's key rows under its class name and its morph alias.
     *
     * @return Collection<int, SubjectKey>
     */
    protected function rows(string $subjectType, string $subjectId, bool $lock = false): Collection
    {
        return SubjectKey::query()
            ->whereIn('subject_type', MorphTypes::variants($subjectType))
            ->where('subject_id', $subjectId)
            ->when($lock, fn (Builder $query) => $query->sharedLock())
            ->get();
    }

    protected function cacheKey(string $subjectType, string $subjectId): string
    {
        return $subjectType."\0".$subjectId;
    }
}
