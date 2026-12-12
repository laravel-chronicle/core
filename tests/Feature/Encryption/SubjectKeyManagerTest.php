<?php

declare(strict_types=1);

use Chronicle\Encryption\KeyEncryptionManager;
use Chronicle\Encryption\LocalKeyEncryptionProvider;
use Chronicle\Encryption\SubjectKey;
use Chronicle\Encryption\SubjectKeyManager;
use Chronicle\Exceptions\EncryptionException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config()->set('chronicle.encryption.kek', [
        'provider' => LocalKeyEncryptionProvider::class,
        'key' => base64_encode(str_repeat("\x33", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
        'id' => 'local',
    ]);
});

it('creates, wraps and persists a DEK on first use', function () {
    $manager = app(SubjectKeyManager::class);

    $dek = $manager->getOrCreate('App\\Models\\User', '1');

    expect(strlen($dek))->toBe(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);

    $row = SubjectKey::query()->where('subject_id', '1')->firstOrFail();
    expect($row->status)->toBe('active')
        ->and($row->wrapped_dek)->not->toBeNull()
        ->and($row->wrapped_dek)->not->toContain(base64_encode($dek)) // never store plaintext DEK
        ->and($row->kek_id)->toBe('local');
});

it('returns the same DEK on subsequent calls and does not create a second row', function () {
    $manager = app(SubjectKeyManager::class);

    $first = $manager->getOrCreate('App\\Models\\User', '1');
    $second = $manager->getOrCreate('App\\Models\\User', '1');

    expect($second)->toBe($first)
        ->and(SubjectKey::query()->where('subject_id', '1')->count())->toBe(1);
});

it('unwraps a persisted DEK in a fresh manager (no shared cache)', function () {
    app(SubjectKeyManager::class)->getOrCreate('App\\Models\\User', '1');

    // A brand-new manager instance has an empty process-local cache.
    $fresh = new SubjectKeyManager(app(KeyEncryptionManager::class));

    expect(strlen($fresh->getOrCreate('App\\Models\\User', '1')))
        ->toBe(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
});

it('persists the DEK again after the transaction that created it rolled back', function () {
    $manager = app(SubjectKeyManager::class);

    try {
        DB::transaction(function () use ($manager) {
            $manager->getOrCreate('App\\Models\\User', '1');

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
        //
    }

    $dek = $manager->getOrCreate('App\\Models\\User', '1');

    $fresh = new SubjectKeyManager(app(KeyEncryptionManager::class));

    expect(SubjectKey::query()->where('subject_id', '1')->count())->toBe(1)
        ->and($fresh->getOrCreate('App\\Models\\User', '1'))->toBe($dek);
});

it('does not report a rolled-back DEK as active', function () {
    $manager = app(SubjectKeyManager::class);

    try {
        DB::transaction(function () use ($manager) {
            $manager->getOrCreate('App\\Models\\User', '1');

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
        //
    }

    expect($manager->stateFor('App\\Models\\User', '1')->dek)->toBeNull();
});

it('keeps a subject erased in the same transaction erased once it commits', function () {
    $manager = app(SubjectKeyManager::class);

    DB::transaction(function () use ($manager) {
        $manager->getOrCreate('App\\Models\\User', '1');
        $manager->destroy('App\\Models\\User', '1');
    });

    expect($manager->stateFor('App\\Models\\User', '1')->erased)->toBeTrue()
        ->and(fn () => $manager->getOrCreate('App\\Models\\User', '1'))
        ->toThrow(EncryptionException::class);
});

it('destroys the DEK: nulls wrapped_dek, tombstones the row, purges cache', function () {
    $manager = app(SubjectKeyManager::class);
    $manager->getOrCreate('App\\Models\\User', '1');

    $manager->destroy('App\\Models\\User', '1');

    $row = SubjectKey::query()->where('subject_id', '1')->firstOrFail();
    expect($row->isErased())->toBeTrue()
        ->and($row->wrapped_dek)->toBeNull()
        ->and($row->erased_at)->not->toBeNull();
});

it('does NOT resurrect an erased subject (erased stays erased)', function () {
    $manager = app(SubjectKeyManager::class);
    $manager->getOrCreate('App\\Models\\User', '1');
    $manager->destroy('App\\Models\\User', '1');

    $manager->getOrCreate('App\\Models\\User', '1');
})->throws(EncryptionException::class);

it('is idempotent: destroying twice is a no-op', function () {
    $manager = app(SubjectKeyManager::class);
    $manager->getOrCreate('App\\Models\\User', '1');

    $manager->destroy('App\\Models\\User', '1');
    $manager->destroy('App\\Models\\User', '1');

    expect(SubjectKey::query()->where('subject_id', '1')->count())->toBe(1);
});

it('tombstones a never-seen subject so it can never mint a key', function () {
    $manager = app(SubjectKeyManager::class);

    $manager->destroy('App\\Models\\User', '99');

    $row = SubjectKey::query()->where('subject_id', '99')->firstOrFail();
    expect($row->isErased())->toBeTrue()
        ->and($row->wrapped_dek)->toBeNull()
        ->and(fn () => $manager->getOrCreate('App\\Models\\User', '99'))
        ->toThrow(EncryptionException::class);
});

it('uses the key another writer created first', function () {
    $theirs = str_repeat("\x07", SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
    $done = false;

    // Two requests for a subject without a key both find none. The other one
    // stores its key between our look-up and our insert.
    DB::listen(function () use ($theirs, &$done) {
        if ($done) {
            return;
        }

        $done = true;
        DB::table('chronicle_subject_keys')->insert([
            'id' => '01J2Q5M2M8M0P0X2A9BTD3M7D1',
            'subject_type' => 'App\\Models\\User',
            'subject_id' => '1',
            'wrapped_dek' => app(KeyEncryptionManager::class)->provider()->wrap($theirs),
            'kek_id' => 'local',
            'status' => 'active',
            'created_at' => now(),
        ]);
    });

    expect(app(SubjectKeyManager::class)->getOrCreate('App\\Models\\User', '1'))->toBe($theirs)
        ->and($done)->toBeTrue()
        ->and(SubjectKey::query()->where('subject_id', '1')->count())->toBe(1);
});
