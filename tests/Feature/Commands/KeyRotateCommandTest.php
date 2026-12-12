<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Signing\Ed25519SigningProvider;

it('refuses with an actionable message when the target key is not in the ring', function () {
    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'nonexistent-key'])
        ->expectsOutputToContain('not configured')
        ->assertFailed();
});

it('refuses when the target key is already the active key', function () {
    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'chronicle-dev-key'])
        ->expectsOutputToContain('already the active key')
        ->assertFailed();
});

it('refuses when the target key is verify-only', function () {
    config([
        'chronicle.signing.keys.verify-only-key' => [
            'provider' => Ed25519SigningProvider::class,
            'algorithm' => 'ed25519',
            'public_key' => config('chronicle.signing.keys.chronicle-dev-key.public_key'),
            // no private_key -> verify-only
        ],
    ]);

    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'verify-only-key'])
        ->expectsOutputToContain('verify-only')
        ->assertFailed();
});

it('fails with an actionable message when the ledger is empty', function () {
    // Valid second key with signing material - passes config validation, fails at checkpoint
    config([
        'chronicle.signing.keys.next-key' => [
            'provider' => Ed25519SigningProvider::class,
            'algorithm' => 'ed25519',
            'private_key' => config('chronicle.signing.keys.chronicle-dev-key.private_key'),
            'public_key' => config('chronicle.signing.keys.chronicle-dev-key.public_key'),
        ],
    ]);

    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'next-key'])
        ->expectsOutputToContain('ledger is empty')
        ->assertFailed();
});

it('creates exactly one boundary checkpoint on success', function () {
    $this->useEloquentDriver();

    config([
        'chronicle.signing.keys.next-key' => [
            'provider' => Ed25519SigningProvider::class,
            'algorithm' => 'ed25519',
            'private_key' => config('chronicle.signing.keys.chronicle-dev-key.private_key'),
            'public_key' => config('chronicle.signing.keys.chronicle-dev-key.public_key'),
        ],
    ]);

    Chronicle::record()
        ->actor('system')
        ->action('rotation.test')
        ->subject(ref('ledger'))
        ->commit();

    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'next-key'])
        ->assertSuccessful();

    expect(Checkpoint::count())->toBe(1);
});

it('prints the CHRONICLE_ACTIVE_KEY instruction on success', function () {
    $this->useEloquentDriver();

    config([
        'chronicle.signing.keys.next-key' => [
            'provider' => Ed25519SigningProvider::class,
            'algorithm' => 'ed25519',
            'private_key' => config('chronicle.signing.keys.chronicle-dev-key.private_key'),
            'public_key' => config('chronicle.signing.keys.chronicle-dev-key.public_key'),
        ],
    ]);

    Chronicle::record()
        ->actor('system')
        ->action('rotation.test')
        ->subject(ref('ledger'))
        ->commit();

    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'next-key'])
        ->expectsOutputToContain('CHRONICLE_ACTIVE_KEY=next-key')
        ->assertSuccessful();
});

/**
 * Add a second key with signing material to the ring, ready to rotate to.
 */
function addNextKey(): void
{
    config([
        'chronicle.signing.keys.next-key' => config('chronicle.signing.keys.chronicle-dev-key'),
    ]);
}

it('creates a boundary checkpoint in every stream', function () {
    $this->useEloquentDriver();
    addNextKey();

    recordInStream('default');
    recordInStream('tenant:1');
    recordInStream('tenant:2');

    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'next-key'])
        ->expectsOutputToContain('Stream:    tenant:1')
        ->expectsOutputToContain('Stream:    tenant:2')
        ->expectsOutputToContain('CHRONICLE_ACTIVE_KEY=next-key')
        ->expectsOutputToContain('php artisan chronicle:verify --all-streams')
        ->assertSuccessful();

    expect(Checkpoint::query()->orderBy('stream')->pluck('key_id', 'stream')->all())->toBe([
        'default' => 'chronicle-dev-key',
        'tenant:1' => 'chronicle-dev-key',
        'tenant:2' => 'chronicle-dev-key',
    ]);
});

it('rotates when the default stream is empty', function () {
    $this->useEloquentDriver();
    addNextKey();

    recordInStream('tenant:1');

    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'next-key'])
        ->expectsOutputToContain('CHRONICLE_ACTIVE_KEY=next-key')
        ->assertSuccessful();

    expect(Checkpoint::query()->pluck('stream')->all())->toBe(['tenant:1']);
});

it('skips a stream whose entries were all pruned', function () {
    $this->useEloquentDriver();
    addNextKey();

    recordInStream('default');
    recordInStream('tenant:1');
    Entry::query()->inStream('tenant:1')->toBase()->delete();

    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'next-key'])->assertSuccessful();

    expect(Checkpoint::query()->pluck('stream')->all())->toBe(['default']);
});

it('says nothing about streams on a ledger without them', function () {
    $this->useEloquentDriver();
    addNextKey();

    recordInStream('default');

    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'next-key'])
        ->doesntExpectOutputToContain('tream')
        ->assertSuccessful();
});

it('does not hand over the new key when a stream could not be checkpointed', function () {
    $this->useEloquentDriver();
    addNextKey();

    recordInStream('default');
    recordInStream('tenant:1');

    Checkpoint::creating(function (Checkpoint $checkpoint): void {
        if ($checkpoint->stream === 'tenant:1') {
            throw new RuntimeException('disk full');
        }
    });

    $this->artisan('chronicle:key:rotate', ['newKeyId' => 'next-key'])
        ->expectsOutputToContain('Failed to create boundary checkpoint in stream [tenant:1]: disk full')
        ->doesntExpectOutputToContain('CHRONICLE_ACTIVE_KEY')
        ->assertFailed();
});
