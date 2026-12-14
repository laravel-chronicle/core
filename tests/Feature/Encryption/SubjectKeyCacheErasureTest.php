<?php

declare(strict_types=1);

use Chronicle\Contracts\KeyEncryptionProvider;
use Chronicle\Encryption\KeyEncryptionManager;
use Chronicle\Encryption\LocalKeyEncryptionProvider;
use Chronicle\Encryption\SubjectKeyManager;
use Chronicle\Entry\Entry;
use Chronicle\Exceptions\EncryptionException;
use Chronicle\Facades\Chronicle;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;

/**
 * Counts unwraps, otherwise the local provider. A long-running worker and a
 * second process are modelled as two SubjectKeyManager instances.
 */
final class CountingKeyEncryptionProvider implements KeyEncryptionProvider
{
    public static int $unwraps = 0;

    protected LocalKeyEncryptionProvider $inner;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config)
    {
        $this->inner = new LocalKeyEncryptionProvider($config);
    }

    public function wrap(string $dek): string
    {
        return $this->inner->wrap($dek);
    }

    public function unwrap(string $wrapped): string
    {
        self::$unwraps++;

        return $this->inner->unwrap($wrapped);
    }

    public function kekId(): string
    {
        return $this->inner->kekId();
    }
}

beforeEach(function () {
    $this->useEloquentDriver();
    Relation::morphMap([], false);
    CountingKeyEncryptionProvider::$unwraps = 0;
    config([
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.fields' => ['metadata', 'context', 'diff'],
        'chronicle.encryption.kek' => [
            'provider' => CountingKeyEncryptionProvider::class,
            'key' => base64_encode(str_repeat("\x33", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
            'id' => 'local',
        ],
    ]);
});

afterEach(fn () => Relation::morphMap([], false));

function otherProcess(): SubjectKeyManager
{
    return new SubjectKeyManager(app(KeyEncryptionManager::class));
}

it('sees an erasure done by another process after caching the key', function () {
    $worker = new SubjectKeyManager(app(KeyEncryptionManager::class));
    $worker->getOrCreate('App\\Models\\User', '1');

    otherProcess()->destroy('App\\Models\\User', '1');

    expect($worker->stateFor('App\\Models\\User', '1')->erased)->toBeTrue()
        ->and(fn () => $worker->getOrCreate('App\\Models\\User', '1'))->toThrow(EncryptionException::class);
});

it('sees an erasure done under the morph alias after caching the class name', function () {
    Relation::morphMap(['user' => 'App\\Models\\User']);

    $worker = new SubjectKeyManager(app(KeyEncryptionManager::class));
    $worker->getOrCreate('App\\Models\\User', '1');

    otherProcess()->destroy('user', '1');

    expect($worker->stateFor('App\\Models\\User', '1')->erased)->toBeTrue();
});

it('leaves a new entry cleartext when another process erased the subject', function () {
    // The container's manager is the long-running worker's.
    Chronicle::record()->actor(ref('a'))->action('order.placed')->subject(ref('s2'))
        ->metadata(['email' => 'client@example.com'])->commit();

    otherProcess()->destroy('stdClass', 's2');

    Chronicle::record()->actor(ref('a'))->action('post.erase')->subject(ref('s2'))
        ->metadata(['note' => 'no-pii'])->commit();

    $entry = Entry::query()->where('action', 'post.erase')->firstOrFail();
    expect($entry->metadata)->toBe(['note' => 'no-pii']);
});

it('does not use a cached key whose row was deleted', function () {
    $worker = new SubjectKeyManager(app(KeyEncryptionManager::class));
    $cached = $worker->getOrCreate('App\\Models\\User', '1');

    DB::table('chronicle_subject_keys')->delete();

    $state = $worker->stateFor('App\\Models\\User', '1');

    expect($state->dek)->toBeNull()
        ->and($state->erased)->toBeFalse()
        ->and($worker->getOrCreate('App\\Models\\User', '1'))->not->toBe($cached);
});

it('checks the row but does not unwrap again on cache hits', function () {
    $worker = new SubjectKeyManager(app(KeyEncryptionManager::class));
    $dek = $worker->getOrCreate('App\\Models\\User', '1');

    $queries = 0;
    DB::listen(function ($query) use (&$queries) {
        if (str_contains($query->sql, 'subject_keys')) {
            $queries++;
        }
    });

    foreach (range(1, 10) as $ignored) {
        expect($worker->stateFor('App\\Models\\User', '1')->dek)->toBe($dek);
    }

    expect(CountingKeyEncryptionProvider::$unwraps)->toBe(0)
        ->and($queries)->toBe(10);
});

it('does not use a cached key whose row was replaced by another process', function () {
    $worker = new SubjectKeyManager(app(KeyEncryptionManager::class));
    $old = $worker->getOrCreate('App\\Models\\User', '1');

    DB::table('chronicle_subject_keys')->delete();
    $new = otherProcess()->getOrCreate('App\\Models\\User', '1');

    expect($new)->not->toBe($old)
        ->and($worker->getOrCreate('App\\Models\\User', '1'))->toBe($new)
        ->and($worker->stateFor('App\\Models\\User', '1')->dek)->toBe($new);
});
