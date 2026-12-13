<?php

declare(strict_types=1);

use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Contracts\SigningProvider;
use Chronicle\Signing\EcdsaSigningProvider;
use Chronicle\Signing\Ed25519SigningProvider;
use Chronicle\Signing\KeyRing;
use Chronicle\Tests\Fakes\NamelessSigningProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(fn () => $this->useEloquentDriver());

/** @param array<string, array<string, mixed>> $keys */
function useSigningKeys(array $keys, string $active = 'main'): void
{
    config(['chronicle.signing' => ['active' => $active, 'keys' => $keys]]);
    forgetSigningKeys();
}

function forgetSigningKeys(): void
{
    foreach ([KeyRing::class, SigningProvider::class, CheckpointCreator::class] as $class) {
        app()->forgetInstance($class);
    }
}

/** An Ed25519 key of the ring, with a new pair. */
function ed25519Key(array $with = []): array
{
    $pair = sodium_crypto_sign_keypair();

    return $with + [
        'provider' => Ed25519SigningProvider::class,
        'algorithm' => 'ed25519',
        'private_key' => base64_encode(sodium_crypto_sign_secretkey($pair)),
        'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)),
    ];
}

/** An ECDSA P-256 key of the ring, with a new pair. */
function ecdsaKey(array $with = []): array
{
    $pair = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    openssl_pkey_export($pair, $private);

    return $with + [
        'provider' => EcdsaSigningProvider::class,
        'algorithm' => 'ecdsa-p256',
        'private_key' => $private,
        'public_key' => openssl_pkey_get_details($pair)['key'],
    ];
}

it('passes when the active key signs and its public key accepts it', function (Closure $key) {
    useSigningKeys(['main' => $key()]);

    expect(doctorResults('Signing'))->toBe(['ok: main signs, and its public key accepts the signature']);
})->with(['ed25519' => fn () => ed25519Key(), 'ecdsa' => fn () => ecdsaKey()]);

it('works with the flat signing config from before the key ring', function () {
    $key = ed25519Key();
    config(['chronicle.signing' => ['key_id' => 'old', 'private_key' => $key['private_key'], 'public_key' => $key['public_key']]]);
    forgetSigningKeys();

    expect(doctorResults('Signing'))->toBe(['ok: old signs, and its public key accepts the signature']);
});

it('reports an active key that cannot be loaded', function (array $with, string $message) {
    useSigningKeys(['main' => ed25519Key($with)]);

    expect(doctorResults('Signing'))->toBe(["failure: The active key main can't be loaded: $message"])
        ->and(doctorFixes('Signing'))->toBe(['Set its keys in .env or in chronicle.signing.keys. chronicle:key:generate makes a pair. If the config is cached, cache it again.']);
})->with([
    'no keys' => [['private_key' => null, 'public_key' => null], 'Missing public_key: set the environment variable to a base64-encoded key.'],
    'not base64' => [['public_key' => '***'], 'Invalid public_key: value must be valid base64.'],
]);

it('reports an active key that is not in the ring', function () {
    useSigningKeys(['main' => ed25519Key()], active: 'gone');

    expect(doctorResults('Signing'))->toBe(['failure: The active key gone can\'t be loaded: No signing key configured with ID "gone".']);
});

it('reports an active key that can only verify', function () {
    useSigningKeys(['main' => ed25519Key(['private_key' => null])]);

    expect(doctorResults('Signing'))
        ->toBe(["failure: The active key main can't sign: Cannot sign: this Ed25519 provider was configured with no private key (verify-only)."])
        ->and(doctorFixes('Signing'))->toBe(['Give it a private key, or make a key that has one the active key.']);
});

it('reports a public key of another pair', function (Closure $key) {
    useSigningKeys(['main' => $key()]);

    expect(doctorResults('Signing'))->toBe(['failure: The public key of main does not belong to its private key'])
        ->and(doctorFixes('Signing'))->toBe(['Set the public key that chronicle:key:generate printed with the private key.']);
})->with([
    'ed25519' => fn () => ed25519Key(['public_key' => ed25519Key()['public_key']]),
    'ecdsa' => fn () => ecdsaKey(['public_key' => ecdsaKey()['public_key']]),
]);

it('goes on with the other keys when the signature cannot be verified', function () {
    $provider = Mockery::mock(SigningProvider::class, ['keyId' => 'main', 'algorithm' => 'ed25519', 'sign' => 'x']);
    $provider->shouldReceive('verify')->andThrow(new RuntimeException('no access'));
    $ring = Mockery::mock(KeyRing::class);
    $ring->shouldReceive('active')->andReturn($provider);
    $ring->shouldReceive('all')->once()->andReturn([]);
    app()->instance(KeyRing::class, $ring);

    expect(doctorResults('Signing'))->toBe(["failure: The signature of main can't be verified: no access"]);
});

it('reports a public key that is not a key', function () {
    useSigningKeys(['main' => ecdsaKey(['public_key' => 'not a key'])]);

    expect(doctorResults('Signing')[0])->toStartWith("failure: The signature of main can't be verified: ");
});

it('reports an algorithm in the config that is not the one of the key', function () {
    useSigningKeys(['main' => ecdsaKey(['algorithm' => 'ed25519'])]);
    recordInStream('default');
    app(CheckpointCreator::class)->create();

    // Its checkpoints cannot be verified either, for the same reason: said once.
    expect(doctorResults('Signing'))->toBe(['failure: main signs with ecdsa-p256, but chronicle.signing.keys says ed25519'])
        ->and(doctorFixes('Signing'))->toBe(['Set its algorithm to ecdsa-p256.']);
});

it('reports every other key that cannot be loaded', function () {
    useSigningKeys([
        'main' => ed25519Key(),
        'retired' => ed25519Key(['private_key' => null]),
        'broken' => ed25519Key(['public_key' => null]),
        'unknown' => ['provider' => 'App\\Gone', 'algorithm' => 'ed25519'],
        'bare' => [],
    ]);

    expect(doctorResults('Signing'))->toBe([
        'ok: main signs, and its public key accepts the signature',
        "failure: The key broken can't be loaded: Missing public_key: set the environment variable to a base64-encoded key.",
        "failure: The key unknown can't be loaded: Chronicle signing provider [App\\Gone] must implement ".SigningProvider::class.'.',
        "failure: The key bare can't be loaded: Chronicle signing provider [null] must implement ".SigningProvider::class.'.',
    ])->and(doctorFixes('Signing')[1])->toBe('A retired key still needs its provider, algorithm and public_key.');
});

it('reports checkpoints signed with a key that is not in the ring', function () {
    useSigningKeys(['old' => ed25519Key()], active: 'old');

    foreach (['default', 'tenant:1'] as $stream) {
        recordInStream($stream);
        app(CheckpointCreator::class)->create($stream);
    }

    useSigningKeys(['main' => ed25519Key()]);

    expect(doctorResults('Signing'))->toBe([
        'ok: main signs, and its public key accepts the signature',
        'failure: 2 checkpoints were signed with old (ed25519), which is not in chronicle.signing.keys',
    ])->and(doctorFixes('Signing')[1])->toBe('Add the key back with its public_key. Its private key is not needed.');
});

it('still checks the other keys and the checkpoints when the active key is broken', function () {
    useSigningKeys(['old' => ed25519Key()], active: 'old');
    recordInStream('default');
    app(CheckpointCreator::class)->create();
    useSigningKeys(['main' => ed25519Key(['public_key' => null]), 'broken' => ed25519Key(['public_key' => null])]);

    $results = doctorResults('Signing');

    expect($results)->toHaveCount(3)
        ->and($results[0])->toStartWith('failure: The active key main')
        ->and($results[1])->toStartWith('failure: The key broken')
        ->and($results[2])->toStartWith('failure: 1 checkpoint was signed with old (ed25519)');
});

it('does not report a key twice when it signed checkpoints and cannot be loaded', function () {
    useSigningKeys(['old' => ed25519Key()], active: 'old');
    recordInStream('default');
    app(CheckpointCreator::class)->create();
    useSigningKeys(['main' => ed25519Key(), 'old' => ed25519Key(['public_key' => null])]);

    expect(doctorResults('Signing'))->toHaveCount(2);
});

it('reports a pair that was replaced under the same ID', function (bool $another) {
    useSigningKeys(['main' => $old = ed25519Key()]);
    recordInStream('default');
    app(CheckpointCreator::class)->create();
    $new = ed25519Key();
    useSigningKeys(['main' => $new]);

    if ($another) {
        // Signed with the new pair: now only the oldest one tells.
        $this->travel(1)->minutes();
        recordInStream('default');
        app(CheckpointCreator::class)->create();
    }

    expect(doctorResults('Signing'))->toBe([
        'ok: main signs, and its public key accepts the signature',
        'failure: main does not accept the signature of a stored checkpoint',
    ])->and(doctorFixes('Signing')[1])->toBe('If its keys were replaced, put the old ones back and give the new pair an ID of its own. If not, run chronicle:verify.');

    useSigningKeys(['main' => $old]);

    // With checkpoints of both pairs no config is right for all of them.
    expect(doctorResults('Signing'))->toHaveCount($another ? 2 : 1);
})->with(['right away' => false, 'after another checkpoint' => true]);

it('does not suggest a new pair for a key that has checkpoints', function () {
    useSigningKeys(['main' => ed25519Key()]);
    recordInStream('default');
    app(CheckpointCreator::class)->create();
    useSigningKeys(['main' => ed25519Key(['private_key' => null, 'public_key' => null])]);

    expect(doctorResults('Signing'))->toHaveCount(1)
        ->and(doctorFixes('Signing'))->toBe(['Put back the keys its checkpoints were signed with, in .env or in chronicle.signing.keys. If the config is cached, cache it again.']);
});

it('reports a retired key that loads and cannot verify its checkpoints', function () {
    $key = ecdsaKey();
    useSigningKeys(['old' => $key], active: 'old');
    recordInStream('default');
    app(CheckpointCreator::class)->create();
    // As in an .env file that does not turn \n into line breaks.
    $key['public_key'] = str_replace("\n", '\\n', $key['public_key']);
    useSigningKeys(['main' => ed25519Key(), 'old' => ['private_key' => null] + $key]);

    expect(doctorResults('Signing')[1])->toStartWith("failure: The signature of a stored checkpoint can't be verified with old: ")
        ->and(doctorFixes('Signing')[1])->toBe('Check the public_key of old. A PEM needs real line breaks.');
});

it('accepts the signature of a checkpoint from before 1.11', function () {
    useSigningKeys(['main' => $key = ed25519Key()]);
    recordInStream('default');
    $checkpoint = app(CheckpointCreator::class)->create();
    DB::table('chronicle_checkpoints')->update([
        'signature' => base64_encode(sodium_crypto_sign_detached($checkpoint->chain_hash, base64_decode($key['private_key']))),
    ]);

    expect(doctorResults('Signing'))->toBe(['ok: main signs, and its public key accepts the signature']);
});

it('reports a provider that gives another key ID than the one it has in the config', function () {
    useSigningKeys(['main' => ['provider' => NamelessSigningProvider::class, 'algorithm' => 'fake']]);

    expect(doctorResults('Signing')[0])->toBe('failure: The provider of main gives none as its key ID')
        ->and(doctorFixes('Signing')[0])->toBe('Let its keyId() return the key_id of the config it gets.');
});

it('asks a key ring of the application for its keys', function () {
    $provider = new Ed25519SigningProvider(config: ed25519Key(['key_id' => 'vault']));
    $ring = Mockery::mock(KeyRing::class);
    $ring->shouldReceive('active')->andReturn($provider);
    $ring->shouldReceive('all')->andThrow(new RuntimeException('vault is sealed'));
    app()->instance(KeyRing::class, $ring);

    expect(doctorResults('Signing'))->toBe([
        'ok: vault signs, and its public key accepts the signature',
        "failure: The keys of the key ring can't be loaded: vault is sealed",
    ]);
});

it('does not read the checkpoints when the database check failed', function () {
    useSigningKeys(['main' => ed25519Key()]);
    Schema::drop('chronicle_streams');

    expect(doctorResults('Signing'))->toBe([
        'ok: main signs, and its public key accepts the signature',
        'skipped: The keys of stored checkpoints: not checked, because of the database failure',
    ]);
});

it('prints no key material', function (Closure $key) {
    $key = $key();
    useSigningKeys(['main' => $key]);
    Artisan::call('chronicle:doctor');
    $output = Artisan::output();

    expect($output)->toContain('Signing')
        ->not->toContain($key['private_key'])
        ->not->toContain($key['public_key']);
})->with([
    'healthy' => fn () => ed25519Key(),
    'another pair' => fn () => ed25519Key(['public_key' => ed25519Key()['public_key']]),
    'too short' => fn () => ed25519Key(['private_key' => base64_encode('secret-but-short')]),
    'not base64' => fn () => ed25519Key(['private_key' => 'secret, not base64']),
    'ecdsa, not a key' => fn () => ecdsaKey(['private_key' => 'secret, not a key']),
]);
