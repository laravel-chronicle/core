<?php

declare(strict_types=1);

use Chronicle\Encryption\SubjectKey;
use Chronicle\Encryption\SubjectKeyManager;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Verification\IntegrityVerifier;

beforeEach(function () {
    $this->useEloquentDriver();
    config([
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.fields' => ['metadata', 'context', 'diff'],
        'chronicle.encryption.kek.key' => base64_encode(random_bytes(32)),
        'chronicle.encryption.kek.id' => 'local',
    ]);
});

function recordPersonalDataIn(string $stream): void
{
    Chronicle::stream($stream)->record()->actor(ref('a'))->action('order.placed')->subject(ref('person-1'))
        ->metadata(['email' => 'client@example.com'])->commit();
}

it('erases a subject in every stream it appears in, and every stream still verifies', function () {
    recordPersonalDataIn('tenant:1');
    recordPersonalDataIn('tenant:2');
    recordPersonalDataIn('default');

    expect(app('chronicle')->eraseSubject('stdClass', 'person-1', 'dpo@acme.test'))->toBeTrue();

    foreach (Entry::query()->where('action', 'order.placed')->get() as $entry) {
        expect($entry->decryptedMetadata())->toHaveKey('_erased');
    }

    foreach (['default', 'tenant:1', 'tenant:2'] as $stream) {
        expect(app(IntegrityVerifier::class)->forStream($stream)->verify()->isValid())->toBeTrue("stream [$stream] must still verify");
    }
});

it('appends the erasure proof to the stream it is given', function () {
    recordPersonalDataIn('tenant:1');

    app('chronicle')->eraseSubject('stdClass', 'person-1', 'dpo@acme.test', stream: 'tenant:1');

    $proof = Entry::query()->where('action', 'subject.erased')->firstOrFail();

    expect($proof->stream)->toBe('tenant:1')
        ->and(app(IntegrityVerifier::class)->forStream('tenant:1')->verify()->isValid())->toBeTrue();
});

it('keeps one subject key for a subject written in several streams', function () {
    recordPersonalDataIn('tenant:1');
    recordPersonalDataIn('tenant:2');

    expect(app(SubjectKeyManager::class)->stateFor('stdClass', 'person-1')->erased)->toBeFalse()
        ->and(SubjectKey::query()->count())->toBe(1);
});
