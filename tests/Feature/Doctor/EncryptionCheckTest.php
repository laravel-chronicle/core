<?php

declare(strict_types=1);

use Chronicle\Encryption\KeyEncryptionManager;
use Chronicle\Encryption\SubjectKey;
use Chronicle\Encryption\SubjectKeyManager;
use Chronicle\Tests\Fakes\DeniedKeyEncryption;
use Chronicle\Tests\Fakes\ForgetfulKeyEncryption;
use Chronicle\Tests\Fakes\RecordingSubjectBoundProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->useEloquentDriver();
    $this->travelTo('2026-03-01 12:00:00');
    useEncryptionKey();
});

/** Encrypt with a new key, under the same key ID unless one is given. */
function useEncryptionKey(?string $key = null, string $id = 'local'): string
{
    $key ??= base64_encode(random_bytes(32));
    config([
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.kek.key' => $key,
        'chronicle.encryption.kek.id' => $id,
    ]);

    return $key;
}

/** Store a key for a subject, as its first entry does. */
function storeSubjectKey(string $subject): void
{
    (new SubjectKeyManager(app(KeyEncryptionManager::class)))->getOrCreate('stdClass', $subject);
}

it('is off when encryption is off and no subject key is stored', function () {
    config(['chronicle.encryption.enabled' => false, 'chronicle.encryption.kek.key' => null]);

    expect(doctorResults('Encryption'))->toBe(['skipped: Off']);
});

it('passes when the key works', function () {
    expect(doctorResults('Encryption'))->toBe(['ok: The key works']);

    storeSubjectKey('a');

    expect(doctorResults('Encryption'))->toBe(['ok: The key works, and opens the stored subject keys']);
});

it('checks the stored subject keys after encryption was turned off', function () {
    storeSubjectKey('a');
    config(['chronicle.encryption.enabled' => false]);

    expect(doctorResults('Encryption'))->toBe(['ok: Off, and the key still opens the stored subject keys']);

    config(['chronicle.encryption.kek.key' => null]);

    expect(doctorResults('Encryption')[0])->toStartWith("failure: The encryption key can't be loaded: ");
});

it('reports a key that cannot be loaded', function (mixed $key) {
    config(['chronicle.encryption.kek.key' => $key]);

    expect(doctorResults('Encryption'))->toHaveCount(1)
        ->and(doctorResults('Encryption')[0])->toStartWith("failure: The encryption key can't be loaded: CHRONICLE_ENCRYPTION_KEY ")
        ->and(doctorFixes('Encryption'))->toBe(['Set CHRONICLE_ENCRYPTION_KEY, or check chronicle.encryption.kek.']);
})->with(['missing' => null, 'too short' => base64_encode('short')]);

it('reports a key that cannot encrypt and decrypt', function (string $provider, string $message) {
    config(['chronicle.encryption.kek.provider' => $provider]);

    expect(doctorResults('Encryption'))->toBe(["failure: The encryption key can't encrypt and decrypt: $message"])
        ->and(doctorFixes('Encryption'))->toBe(['Set CHRONICLE_ENCRYPTION_KEY, or check chronicle.encryption.kek.']);
})->with([
    'it throws' => [DeniedKeyEncryption::class, 'AccessDenied'],
    'it gives something else back' => [ForgetfulKeyEncryption::class, 'what it decrypted is not what it encrypted'],
]);

it('finds a key that was replaced under the same ID', function () {
    storeSubjectKey('old');
    useEncryptionKey();
    $this->travel(1)->days();
    storeSubjectKey('new');

    expect(doctorResults('Encryption'))->toHaveCount(1)
        ->and(doctorResults('Encryption')[0])->toStartWith("failure: The key can't open a stored subject key (key ID local): ")
        ->and(doctorFixes('Encryption'))->toBe(['Put back the key it was stored with, and keep the current one too: newer subject keys may need it. To change the key, run chronicle:encryption:rotate-kek with the old one.']);
});

it('finds newer subject keys that the old key does not open', function () {
    $old = useEncryptionKey();
    storeSubjectKey('old');
    useEncryptionKey();
    $this->travel(1)->days();
    storeSubjectKey('new');
    useEncryptionKey($old);

    expect(doctorResults('Encryption'))->toHaveCount(1)
        ->and(doctorResults('Encryption')[0])->toStartWith("failure: The key can't open a stored subject key (key ID local): ");
});

it('tries a subject key of each key ID', function () {
    $old = useEncryptionKey();
    storeSubjectKey('a');
    useEncryptionKey(id: '2026');
    storeSubjectKey('b');

    expect(doctorResults('Encryption'))->toHaveCount(1)
        ->and(doctorResults('Encryption')[0])->toContain('(key ID local)');

    $this->artisan('chronicle:encryption:rotate-kek', ['--old-key' => $old])->assertSuccessful();

    expect(doctorResults('Encryption'))->toBe(['ok: The key works, and opens the stored subject keys']);
});

it('does not try erased subjects', function () {
    storeSubjectKey('a');
    app(SubjectKeyManager::class)->destroy('stdClass', 'a');
    useEncryptionKey();

    expect(doctorResults('Encryption'))->toBe(['ok: The key works']);
});

it('stores no subject key', function () {
    doctorResults('Encryption');

    expect(SubjectKey::query()->count())->toBe(0);
});

it('does not read the subject keys when the database check failed', function () {
    Schema::drop('chronicle_legal_holds');

    expect(doctorResults('Encryption'))->toBe([
        'ok: The key works',
        'skipped: The stored subject keys: not checked, because of the database failure',
    ]);

    config(['chronicle.encryption.enabled' => false]);

    expect(doctorResults('Encryption'))->toBe(['skipped: The stored subject keys: not checked, because of the database failure']);
});

it('prints no key material', function () {
    $old = useEncryptionKey();
    storeSubjectKey('a');
    $new = useEncryptionKey();
    $wrapped = SubjectKey::query()->firstOrFail()->wrapped_dek;

    expect(Artisan::call('chronicle:doctor'))->toBe(1)
        ->and(Artisan::output())->not->toContain($old)->not->toContain($new)->not->toContain($wrapped);
});

it('opens stored subject keys with their subject', function () {
    RecordingSubjectBoundProvider::reset();
    config(['chronicle.encryption.kek.provider' => RecordingSubjectBoundProvider::class]);
    storeSubjectKey('a');
    RecordingSubjectBoundProvider::reset();

    expect(doctorResults('Encryption'))->toBe(['ok: The key works, and opens the stored subject keys'])
        ->and(RecordingSubjectBoundProvider::$calls)->toBe([
            ['wrapFor', 'chronicle:doctor', 'round-trip'],
            ['unwrapFor', 'chronicle:doctor', 'round-trip'],
            ['unwrapFor', 'stdClass', 'a'],
        ]);
});

it('fails a stored subject key whose subject was edited', function () {
    config(['chronicle.encryption.kek.provider' => RecordingSubjectBoundProvider::class]);
    storeSubjectKey('a');
    SubjectKey::query()->update(['subject_id' => 'b']);

    expect(doctorResults('Encryption'))->toHaveCount(1)
        ->and(doctorResults('Encryption')[0])->toStartWith("failure: The key can't open a stored subject key (key ID local): ");
});
