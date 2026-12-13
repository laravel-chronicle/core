<?php

declare(strict_types=1);

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Contracts\SigningProvider;
use Chronicle\Entry\Entry;
use Chronicle\Exceptions\SigningKeyUnusableException;
use Chronicle\Exports\ExportManager;
use Chronicle\Facades\Chronicle;
use Chronicle\Reports\ComplianceReport;
use Chronicle\Reports\ReportCheckType;
use Chronicle\Reports\ReportVerifier;
use Chronicle\Signing\EcdsaSigningProvider;
use Chronicle\Signing\KeyRing;
use Chronicle\Verification\CheckpointChainVerifier;
use Chronicle\Verification\ExportVerifier;
use Chronicle\Verification\IntegrityVerifier;
use Chronicle\Verification\VerificationFailure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
 * A key in chronicle.signing.keys that cannot be used, such as an empty or
 * broken public_key (#321). What it signed cannot be checked: that is a
 * failure, but not an invalid signature, as the data may be fine.
 */

const UNUSABLE_KEY_REASON = 'Missing public_key: set the environment variable to a base64-encoded key.';

/**
 * Record an entry under a checkpoint, then an export and a report of it.
 *
 * @return array{Checkpoint, string, string}
 */
function signedWithKeyToBreak(): array
{
    Chronicle::record()->actor('system')->action('key.before')->subject(ref('ledger'))->commit();
    $checkpoint = app(CheckpointCreator::class)->create();
    Entry::query()->whereKey(Entry::query()->value('id'))->update(['checkpoint_id' => $checkpoint->id]);

    $path = sys_get_temp_dir().'/chronicle-unusable-key-'.Str::uuid();
    app(ExportManager::class)->export($path.'/export');
    app(ComplianceReport::class)->generate($path.'/report.html');

    return [$checkpoint, $path.'/export', $path.'/report.html'];
}

function breakSigningKey(string $publicKey = ''): void
{
    config()->set('chronicle.signing.keys.chronicle-dev-key.public_key', $publicKey);
    app()->forgetInstance(KeyRing::class);
    app()->forgetInstance(SigningProvider::class);
}

afterEach(function () {
    if (isset($this->exportPath)) {
        File::deleteDirectory(dirname($this->exportPath));
    }
});

it('says which key cannot be loaded and why', function () {
    breakSigningKey();

    try {
        app(KeyRing::class)->resolve('ed25519', 'chronicle-dev-key');
        $this->fail('No exception');
    } catch (SigningKeyUnusableException $e) {
        expect($e->getMessage())->toBe('The signing key chronicle-dev-key (ed25519) cannot be used: '.UNUSABLE_KEY_REASON)
            ->and($e->keyId)->toBe('chronicle-dev-key')
            ->and($e->getPrevious())->toBeInstanceOf(InvalidArgumentException::class);
    }
});

it('fails a walk at a checkpoint whose key cannot be used, saying so', function (Closure $verify) {
    [$checkpoint, $this->exportPath] = signedWithKeyToBreak();

    breakSigningKey();
    $result = $verify($checkpoint);

    expect($result->isValid())->toBeFalse()
        ->and($result->failureType())->toBe(VerificationFailure::KeyUnusable->value)
        ->and($result->failureDetail())->toBe('The signing key chronicle-dev-key (ed25519) cannot be used: '.UNUSABLE_KEY_REASON);
})->with([
    'verify' => [fn () => app(IntegrityVerifier::class)->verify()],
    'verifyFrom' => [fn (Checkpoint $checkpoint) => app(IntegrityVerifier::class)->verifyFrom($checkpoint)],
    'checkpoint chain' => [fn () => app(CheckpointChainVerifier::class)->verify()],
]);

it('fails an export whose key cannot be used, saying so', function () {
    [, $this->exportPath] = signedWithKeyToBreak();

    breakSigningKey();
    $result = app(ExportVerifier::class)->verify($this->exportPath);

    expect($result->isValid())->toBeFalse()
        ->and($result->failureCode())->toBe(VerificationFailure::KeyUnusable->value)
        ->and($result->failureDetail())->toBe('The signing key chronicle-dev-key (ed25519) cannot be used: '.UNUSABLE_KEY_REASON);
});

it('leaves the signature of a report unchecked when its key cannot be used', function () {
    [, $this->exportPath, $report] = signedWithKeyToBreak();

    breakSigningKey();
    $result = app(ReportVerifier::class)->verify($report);
    $signature = $result->check(ReportCheckType::Signature);

    expect($result->isValid())->toBeFalse()
        ->and($signature?->passed)->toBeNull()
        ->and($signature?->detail)->toBe('The signing key chronicle-dev-key (ed25519) cannot be used: '.UNUSABLE_KEY_REASON)
        ->and($result->check(ReportCheckType::ReportHash)?->passed)->toBeTrue()
        ->and($result->check(ReportCheckType::Values)?->passed)->toBeTrue();
});

it('does not take a key that cannot be used for a report signature', function () {
    breakSigningKey();

    expect(app(ComplianceReport::class)->verify(str_repeat('a', 64), 'c2ln', 'ed25519', 'chronicle-dev-key'))->toBeFalse();
});

it('reports a signature it could not check in chronicle:verify, with the key and the reason', function () {
    [, $this->exportPath] = signedWithKeyToBreak();

    breakSigningKey();

    $this->artisan('chronicle:verify')
        ->expectsOutput('A signature could not be checked.')
        ->expectsOutput('Type: key_unusable')
        ->expectsOutput('Reason: The signing key chronicle-dev-key (ed25519) cannot be used: '.UNUSABLE_KEY_REASON)
        ->doesntExpectOutput('Integrity violation detected.')
        ->assertExitCode(1);
});

it('reports a signature it could not check in chronicle:verify-export, with the key and the reason', function () {
    [, $this->exportPath] = signedWithKeyToBreak();

    breakSigningKey();

    $this->artisan('chronicle:verify-export', ['path' => $this->exportPath])
        ->expectsOutput('The signature could not be checked.')
        ->expectsOutput('Reason: key_unusable')
        ->expectsOutput('The signing key chronicle-dev-key (ed25519) cannot be used: '.UNUSABLE_KEY_REASON)
        ->doesntExpectOutput('Verification failed.')
        ->assertExitCode(1);
});

it('reports a signature it could not check in chronicle:verify-report, with the key and the reason', function () {
    [, $this->exportPath, $report] = signedWithKeyToBreak();

    breakSigningKey();

    $this->artisan('chronicle:verify-report', ['path' => $report])
        ->expectsOutputToContain('Signature: could not be checked. The signing key chronicle-dev-key (ed25519) cannot be used: '.UNUSABLE_KEY_REASON)
        ->expectsOutput('Not verified.')
        ->assertExitCode(1);
});

it('fails a checkpoint whose public key only breaks when it verifies', function () {
    $pair = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    openssl_pkey_export($pair, $private);
    config()->set('chronicle.signing', [
        'enforce_on_boot' => false,
        'active' => 'ec-key',
        'keys' => ['ec-key' => [
            'provider' => EcdsaSigningProvider::class,
            'algorithm' => 'ecdsa-p256',
            'private_key' => $private,
            'public_key' => openssl_pkey_get_details($pair)['key'],
        ]],
    ]);
    app()->forgetInstance(KeyRing::class);
    app()->forgetInstance(SigningProvider::class);
    Chronicle::record()->actor('system')->action('key.before')->subject(ref('ledger'))->commit();
    $checkpoint = app(CheckpointCreator::class)->create();

    // A PEM without its line breaks loads as a key, and openssl only refuses it on use.
    config()->set('chronicle.signing.keys.ec-key.public_key', "-----BEGIN PUBLIC KEY-----\nnot a key\n-----END PUBLIC KEY-----");
    app()->forgetInstance(KeyRing::class);

    $result = app(IntegrityVerifier::class)->verifyFrom($checkpoint);

    expect($result->failureType())->toBe(VerificationFailure::KeyUnusable->value)
        ->and($result->failureDetail())->toStartWith('The signing key ec-key (ecdsa-p256) cannot be used: ');
});

it('says a bound of a range could not be checked when its key cannot be used', function () {
    [$checkpoint, $this->exportPath] = signedWithKeyToBreak();

    breakSigningKey();

    $this->artisan('chronicle:verify', ['--from-checkpoint' => $checkpoint->id])
        ->expectsOutput('From-checkpoint signature could not be checked [key_unusable]: The signing key chronicle-dev-key (ed25519) cannot be used: '.UNUSABLE_KEY_REASON)
        ->assertExitCode(1);
});
