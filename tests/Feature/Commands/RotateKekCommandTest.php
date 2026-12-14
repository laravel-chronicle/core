<?php

declare(strict_types=1);

use Chronicle\Encryption\SubjectKey;
use Chronicle\Encryption\SubjectKeyManager;
use Chronicle\Entry\Entry;
use Chronicle\Facades\Chronicle;
use Chronicle\Tests\Fakes\HookedKeyEncryption;
use Chronicle\Tests\Fakes\RecordingSubjectBoundProvider;
use Chronicle\Verification\IntegrityVerifier;

it('re-wraps DEKs under a new KEK while keeping decryptability and verification', function () {
    $this->useEloquentDriver();

    $oldKey = base64_encode(random_bytes(32));
    config([
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.kek.key' => $oldKey,
        'chronicle.encryption.kek.id' => 'k1',
    ]);

    Chronicle::record()->actor(ref('a'))->action('order.placed')->subject(ref('s2'))
        ->metadata(['email' => 'client@example.com'])->commit();

    expect(SubjectKey::query()->firstOrFail()->kek_id)->toBe('k1');

    // New KEK becomes the configured one; old key passed to the command.
    $newKey = base64_encode(random_bytes(32));
    config(['chronicle.encryption.kek.key' => $newKey, 'chronicle.encryption.kek.id' => 'k2']);

    $this->artisan('chronicle:encryption:rotate-kek', ['--old-key' => $oldKey, '--old-kek-id' => 'k1'])
        ->assertExitCode(0);

    // Row re-wrapped under k2; entries untouched.
    expect(SubjectKey::query()->firstOrFail()->kek_id)->toBe('k2');

    // Fresh manager (empty DEK cache) must unwrap under the NEW KEK and decrypt.
    app()->forgetInstance(SubjectKeyManager::class);
    $entry = Entry::query()->where('action', 'order.placed')->firstOrFail();
    expect($entry->decryptedMetadata())->toBe(['email' => 'client@example.com'])
        ->and(app(IntegrityVerifier::class)->verify()->isValid())->toBeTrue();
});

it('is idempotent: a second run skips already-rotated rows', function () {
    $this->useEloquentDriver();

    $oldKey = base64_encode(random_bytes(32));
    config([
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.kek.key' => $oldKey,
        'chronicle.encryption.kek.id' => 'k1',
    ]);
    Chronicle::record()->actor(ref('a'))->action('order.placed')->subject(ref('s2'))
        ->metadata(['email' => 'client@example.com'])->commit();

    $newKey = base64_encode(random_bytes(32));
    config(['chronicle.encryption.kek.key' => $newKey, 'chronicle.encryption.kek.id' => 'k2']);

    $this->artisan('chronicle:encryption:rotate-kek', ['--old-key' => $oldKey, '--old-kek-id' => 'k1'])->assertExitCode(0);
    // Second run: rows are already k2 and are skipped (no unwrap attempted with the stale old key).
    $this->artisan('chronicle:encryption:rotate-kek', ['--old-key' => $oldKey, '--old-kek-id' => 'k1'])->assertExitCode(0);

    expect(SubjectKey::query()->firstOrFail()->kek_id)->toBe('k2');
});

it('leaves a subject erased during the run erased, with no wrapped DEK', function () {
    $this->useEloquentDriver();

    $oldKey = base64_encode(random_bytes(32));
    config([
        'chronicle.encryption.enabled' => true,
        'chronicle.encryption.kek.provider' => HookedKeyEncryption::class,
        'chronicle.encryption.kek.key' => $oldKey,
        'chronicle.encryption.kek.id' => 'k1',
    ]);
    Chronicle::record()->actor(ref('a'))->action('order.placed')->subject(ref('s2'))
        ->metadata(['email' => 'client@example.com'])->commit();

    $row = SubjectKey::query()->firstOrFail();
    $subjectType = $row->subject_type;
    $subjectId = $row->subject_id;

    config(['chronicle.encryption.kek.key' => base64_encode(random_bytes(32)), 'chronicle.encryption.kek.id' => 'k2']);

    // The subject is erased after rotate-kek read the row and unwrapped its DEK,
    // before the re-wrapped DEK is written.
    HookedKeyEncryption::$beforeWrap = function () use ($subjectType, $subjectId): void {
        app(SubjectKeyManager::class)->destroy($subjectType, $subjectId);
    };

    $this->artisan('chronicle:encryption:rotate-kek', ['--old-key' => $oldKey, '--old-kek-id' => 'k1'])
        ->expectsOutputToContain('0 re-wrapped, 0 already current, 1 erased or changed during the run')
        ->assertExitCode(0);

    $row = SubjectKey::query()->firstOrFail();
    expect(SubjectKey::query()->count())->toBe(1)
        ->and($row->status)->toBe('erased')
        ->and($row->wrapped_dek)->toBeNull()
        ->and($row->kek_id)->toBe('k1');
});

it('unwraps and wraps each row with its own subject', function () {
    $this->useEloquentDriver();
    RecordingSubjectBoundProvider::reset();

    $oldKey = base64_encode(random_bytes(32));
    $newKey = base64_encode(random_bytes(32));
    config(['chronicle.encryption.kek' => [
        'provider' => RecordingSubjectBoundProvider::class,
        'key' => $oldKey,
        'id' => 'k1',
    ]]);

    $old = new RecordingSubjectBoundProvider(['key' => $oldKey, 'id' => 'k1']);
    $legacyDek = random_bytes(32);
    $boundDek = random_bytes(32);

    $row = fn (string $id, ?string $wrapped, string $status) => SubjectKey::query()->create([
        'subject_type' => 'App\\Models\\User',
        'subject_id' => $id,
        'wrapped_dek' => $wrapped,
        'kek_id' => 'k1',
        'status' => $status,
        'created_at' => now(),
    ]);
    $row('1', $old->wrap($legacyDek), 'active');
    $row('2', $old->wrapFor($boundDek, 'App\\Models\\User', '2'), 'active');
    $row('3', null, 'erased');

    config(['chronicle.encryption.kek' => [
        'provider' => RecordingSubjectBoundProvider::class,
        'key' => $newKey,
        'id' => 'k2',
    ]]);
    RecordingSubjectBoundProvider::reset();

    $this->artisan('chronicle:encryption:rotate-kek', ['--old-key' => $oldKey, '--old-kek-id' => 'k1'])
        ->assertExitCode(0);

    $new = new RecordingSubjectBoundProvider(['key' => $newKey, 'id' => 'k2']);
    $one = SubjectKey::query()->where('subject_id', '1')->firstOrFail();
    $two = SubjectKey::query()->where('subject_id', '2')->firstOrFail();
    $three = SubjectKey::query()->where('subject_id', '3')->firstOrFail();

    expect($one->kek_id)->toBe('k2')
        ->and($one->wrapped_dek)->toStartWith('bound:')
        ->and($new->unwrapFor((string) $one->wrapped_dek, 'App\\Models\\User', '1'))->toBe($legacyDek)
        ->and($two->kek_id)->toBe('k2')
        ->and($two->wrapped_dek)->toStartWith('bound:')
        ->and($new->unwrapFor((string) $two->wrapped_dek, 'App\\Models\\User', '2'))->toBe($boundDek)
        ->and($three->kek_id)->toBe('k1')
        ->and($three->wrapped_dek)->toBeNull();

    $calls = array_values(array_filter(
        RecordingSubjectBoundProvider::$calls,
        fn (array $c) => in_array($c[0], ['unwrapFor', 'wrapFor'], true) && $c[2] !== '',
    ));
    expect(array_slice($calls, 0, 4))->toBe([
        ['unwrapFor', 'App\\Models\\User', '1'],
        ['wrapFor', 'App\\Models\\User', '1'],
        ['unwrapFor', 'App\\Models\\User', '2'],
        ['wrapFor', 'App\\Models\\User', '2'],
    ]);
});
