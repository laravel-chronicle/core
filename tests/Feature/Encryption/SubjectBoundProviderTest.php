<?php

declare(strict_types=1);

use Chronicle\Encryption\KeyEncryptionManager;
use Chronicle\Encryption\LocalKeyEncryptionProvider;
use Chronicle\Encryption\SubjectKey;
use Chronicle\Encryption\SubjectKeyManager;
use Chronicle\Exceptions\EncryptionException;
use Chronicle\Tests\Fakes\RecordingSubjectBoundProvider;
use Illuminate\Database\Eloquent\Relations\Relation;

beforeEach(function () {
    Relation::morphMap([], false);
    RecordingSubjectBoundProvider::reset();
    config()->set('chronicle.encryption.kek', [
        'provider' => RecordingSubjectBoundProvider::class,
        'key' => base64_encode(str_repeat("\x33", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
        'id' => 'local',
    ]);
});

afterEach(fn () => Relation::morphMap([], false));

function freshManager(): SubjectKeyManager
{
    return new SubjectKeyManager(app(KeyEncryptionManager::class));
}

it('wraps a new DEK bound to its subject', function () {
    freshManager()->getOrCreate('App\\Models\\User', '1');

    expect(RecordingSubjectBoundProvider::$calls)->toBe([['wrapFor', 'App\\Models\\User', '1']])
        ->and(SubjectKey::query()->firstOrFail()->wrapped_dek)->toStartWith('bound:');
});

it('unwraps with the values of the key row', function () {
    $dek = freshManager()->getOrCreate('App\\Models\\User', '1');
    RecordingSubjectBoundProvider::reset();

    expect(freshManager()->getOrCreate('App\\Models\\User', '1'))->toBe($dek);

    $state = freshManager()->stateFor('App\\Models\\User', '1');

    expect($state->dek)->toBe($dek)
        ->and(RecordingSubjectBoundProvider::$calls)->toBe([
            ['unwrapFor', 'App\\Models\\User', '1'],
            ['unwrapFor', 'App\\Models\\User', '1'],
        ]);
});

it('binds the stored morph alias, not the class name asked for', function () {
    Relation::morphMap(['user' => 'App\\Models\\User']);

    $dek = freshManager()->getOrCreate('user', '1');
    RecordingSubjectBoundProvider::reset();

    $state = freshManager()->stateFor('App\\Models\\User', '1');

    expect($state->dek)->toBe($dek)
        ->and(RecordingSubjectBoundProvider::$calls)->toBe([['unwrapFor', 'user', '1']]);
});

it('unwraps a row read back from the database', function () {
    $dek = freshManager()->getOrCreate('App\\Models\\User', '1');

    $row = SubjectKey::query()->firstOrFail();
    expect($row->wrapped_dek)->toStartWith('bound:');

    expect(freshManager()->getOrCreate('App\\Models\\User', '1'))->toBe($dek);
});

it('unwraps a legacy value written before the provider was subject bound', function () {
    $legacy = (new LocalKeyEncryptionProvider(config('chronicle.encryption.kek')))
        ->wrap($dek = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES));
    SubjectKey::create([
        'subject_type' => 'App\\Models\\User', 'subject_id' => '1', 'wrapped_dek' => $legacy,
        'kek_id' => 'local', 'status' => 'active', 'created_at' => now(),
    ]);

    expect(freshManager()->getOrCreate('App\\Models\\User', '1'))->toBe($dek);
});

it('refuses a new key when the database stores another subject than the one given', function () {
    $driver = SubjectKey::query()->getConnection()->getDriverName();

    if (! in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Needs a database that trims trailing spaces on insert (PostgreSQL, MySQL); SQLite stores the value as given.');
    }

    $subjectId = str_repeat('a', 255).'  ';

    expect(fn () => freshManager()->getOrCreate('App\\Models\\User', $subjectId))
        ->toThrow(EncryptionException::class, 'differs from the one given');

    expect(SubjectKey::query()->where('subject_type', 'App\\Models\\User')->count())->toBe(0);
});
