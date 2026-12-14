<?php

declare(strict_types=1);

use Chronicle\Contracts\KeyEncryptionProvider;
use Chronicle\Contracts\SubjectBoundKeyEncryptionProvider;
use Chronicle\Encryption\CipherEnvelope;
use Chronicle\Encryption\LocalKeyEncryptionProvider;
use Chronicle\Encryption\PayloadCipher;
use Chronicle\Encryption\SubjectKeyManager;
use Chronicle\Encryption\SubjectKeyWrapping;

/*
 * PHP keeps function arguments in exception traces unless
 * zend.exception_ignore_args is on, and it is off by default when no php.ini
 * sets it. A plaintext DEK passed as an argument must not end up there: logs
 * and error trackers read traces (GHSA-3pv4-95w2-273g).
 */

beforeEach(function () {
    $this->ignoreArgs = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');
});

afterEach(function () {
    ini_set('zend.exception_ignore_args', (string) $this->ignoreArgs);
});

/**
 * Whether any argument in the trace of $e (or of a previous exception) holds $needle.
 */
function traceArgsHold(Throwable $e, string $needle): bool
{
    $holds = function (mixed $value, int $depth) use (&$holds, $needle): bool {
        if (is_string($value)) {
            return str_contains($value, $needle);
        }

        if (is_array($value) && $depth < 8) {
            foreach ($value as $item) {
                if ($holds($item, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    };

    for ($t = $e; $t !== null; $t = $t->getPrevious()) {
        foreach ($t->getTrace() as $frame) {
            if ($holds($frame['args'] ?? [], 0)) {
                return true;
            }
        }
    }

    return false;
}

function thrownBy(Closure $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('Expected the call to throw.');
}

it('keeps arguments in traces while this file runs, so the checks below can fail', function () {
    $e = thrownBy(fn () => (function (string $value) {
        throw new RuntimeException('x');
    })('VISIBLE-ARGUMENT'));

    expect(traceArgsHold($e, 'VISIBLE-ARGUMENT'))->toBeTrue();
});

it('leaves the DEK out of the trace when decrypting a tampered envelope fails', function () {
    $cipher = app(PayloadCipher::class);
    $dek = random_bytes(32);
    $envelope = $cipher->encrypt(['email' => 'a@example.com'], $dek, 'aad');
    $tampered = new CipherEnvelope($envelope->nonce, base64_encode(random_bytes(48)));

    $e = thrownBy(fn () => $cipher->decrypt($tampered, $dek, 'aad'));

    expect(traceArgsHold($e, $dek))->toBeFalse()
        ->and($e->getTraceAsString())->not->toContain(substr($dek, 0, 15));
});

it('leaves the DEK out of the trace when encrypting a payload fails', function () {
    $dek = random_bytes(32);

    // Invalid UTF-8 makes json_encode throw inside encrypt().
    $e = thrownBy(fn () => app(PayloadCipher::class)->encrypt(['email' => "\xB1"], $dek, 'aad'));

    expect($e)->toBeInstanceOf(JsonException::class)
        ->and(traceArgsHold($e, $dek))->toBeFalse();
});

it('leaves the DEK out of the trace when a KEK provider fails to wrap it', function () {
    $dek = random_bytes(32);
    $provider = new class implements KeyEncryptionProvider
    {
        public function wrap(#[SensitiveParameter] string $dek): string
        {
            throw new RuntimeException('KEK unavailable');
        }

        public function unwrap(string $wrapped): string
        {
            return '';
        }

        public function kekId(): string
        {
            return 'failing';
        }
    };

    $e = thrownBy(fn () => SubjectKeyWrapping::wrap($provider, $dek, 'App\\User', '1'));

    expect(traceArgsHold($e, $dek))->toBeFalse();
});

it('marks every DEK parameter as sensitive', function (string $class, string $method, string $parameter) {
    $param = collect((new ReflectionMethod($class, $method))->getParameters())
        ->firstOrFail(fn (ReflectionParameter $p) => $p->getName() === $parameter);

    expect($param->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    [KeyEncryptionProvider::class, 'wrap', 'dek'],
    [SubjectBoundKeyEncryptionProvider::class, 'wrapFor', 'dek'],
    [LocalKeyEncryptionProvider::class, 'wrap', 'dek'],
    [SubjectKeyWrapping::class, 'wrap', 'dek'],
    [PayloadCipher::class, 'encrypt', 'dek'],
    [PayloadCipher::class, 'decrypt', 'dek'],
    [PayloadCipher::class, 'assertDek', 'dek'],
    [SubjectKeyManager::class, 'remember', 'dek'],
]);
