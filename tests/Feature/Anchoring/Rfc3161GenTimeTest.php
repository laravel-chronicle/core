<?php

declare(strict_types=1);

/*
 * verify() checks when the token was issued (GHSA-hgxr-g4mm-6q99).
 *
 * A TSA timestamps whatever it is sent, so someone who rewrites the ledger
 * with a valid signing key can get a token for the new digest at any time.
 * The token's genTime, signed by the TSA, has to fall between 15 minutes
 * before the checkpoint's created_at and max_delay_days (default 7) after it.
 */

use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Anchoring\CheckpointDigest;
use Chronicle\Anchoring\Rfc3161TimestampAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

/**
 * A test TSA in a temp dir, made once per test process: CA, timestamping cert
 * and config. EC keys, so it is quick.
 */
function genTimeTsa(): string
{
    static $dir = null;

    if ($dir !== null) {
        return $dir;
    }

    $dir = sys_get_temp_dir().'/chronicle-test-tsa-'.getmypid();
    @mkdir($dir);
    register_shutdown_function(fn () => (new Process(['rm', '-rf', $dir]))->run());

    $run = function (array $command) use ($dir): void {
        $process = new Process($command, $dir);
        $process->mustRun();
    };

    $run(['openssl', 'req', '-x509', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:P-256', '-keyout', 'ca.key', '-out', 'ca.pem', '-days', '30', '-nodes', '-subj', '/CN=Chronicle Test TSA CA']);
    $run(['openssl', 'req', '-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:P-256', '-keyout', 'tsa.key', '-out', 'tsa.csr', '-nodes', '-subj', '/CN=Chronicle Test TSA']);
    file_put_contents("$dir/ext.cnf", "[e]\nextendedKeyUsage = critical, timeStamping\n");
    $run(['openssl', 'x509', '-req', '-in', 'tsa.csr', '-CA', 'ca.pem', '-CAkey', 'ca.key', '-CAcreateserial', '-out', 'tsa.pem', '-days', '30', '-extfile', 'ext.cnf', '-extensions', 'e']);
    file_put_contents("$dir/tsa.cnf", implode("\n", [
        '[tsa]',
        'serial = serial',
        'crypto_device = builtin',
        'signer_cert = tsa.pem',
        'certs = ca.pem',
        'signer_key = tsa.key',
        'signer_digest = sha256',
        'default_policy = 1.2.3.4.1',
        'digests = sha256',
        'accuracy = secs:1',
        'clock_precision_digits = 0',
        'ordering = yes',
        'tsa_name = yes',
        'ess_cert_id_chain = no',
        '',
    ]));
    file_put_contents("$dir/serial", "01\n");

    return $dir;
}

/**
 * A TimeStampResp from the test TSA over the checkpoint's digest, issued now.
 */
function genTimeToken(Checkpoint $checkpoint): string
{
    $dir = genTimeTsa();

    (new Process(['openssl', 'ts', '-query', '-digest', CheckpointDigest::for($checkpoint), '-sha256', '-cert', '-out', 'q.tsq'], $dir))->mustRun();
    (new Process(['openssl', 'ts', '-reply', '-config', 'tsa.cnf', '-section', 'tsa', '-queryfile', 'q.tsq', '-out', 'r.tsr'], $dir))->mustRun();

    return (string) file_get_contents("$dir/r.tsr");
}

function genTimeCheckpoint(Carbon $createdAt, string $chainHash = 'a'): Checkpoint
{
    $cp = new Checkpoint;
    $cp->id = '01J0GENTIMETESTCHECKPOINT0';
    $cp->chain_hash = str_repeat($chainHash, 64);
    $cp->created_at = $createdAt;

    return $cp;
}

/**
 * @param  array<string, mixed>  $config
 */
function genTimeAnchor(array $config = []): Rfc3161TimestampAnchor
{
    return new Rfc3161TimestampAnchor($config + [
        'tsa_url' => 'https://tsa.example.test',
        'tsa_certificate' => genTimeTsa().'/ca.pem',
    ]);
}

function genTimeReceipt(string $token): AnchorReceipt
{
    return new AnchorReceipt('rfc3161', 'https://tsa.example.test', base64_encode($token), now()->toImmutable());
}

beforeEach(function () {
    try {
        $process = new Process(['openssl', 'version']);
        $process->run();
        $available = $process->isSuccessful();
    } catch (Throwable) {
        $available = false;
    }

    if (! $available) {
        $this->markTestSkipped('The openssl CLI is unavailable.');
    }
});

it('passes a token issued right after its checkpoint', function () {
    $cp = genTimeCheckpoint(now()->startOfSecond());

    expect(genTimeAnchor()->verify($cp, genTimeReceipt(genTimeToken($cp))))->toBeTrue();
});

it('fails a fresh token for a rewritten checkpoint that kept its created_at', function () {
    // The attack of GHSA-hgxr-g4mm-6q99: the checkpoint is rewritten and
    // re-signed a month later, and a new token is requested for its digest.
    $rewritten = genTimeCheckpoint(now()->subDays(30)->startOfSecond(), 'b');

    expect(genTimeAnchor()->verify($rewritten, genTimeReceipt(genTimeToken($rewritten))))->toBeFalse();
});

it('checks the token time against the checkpoint', function (int $createdSecondsAgo, bool $valid) {
    $cp = genTimeCheckpoint(now()->startOfSecond()->subSeconds($createdSecondsAgo));

    expect(genTimeAnchor()->verify($cp, genTimeReceipt(genTimeToken($cp))))->toBe($valid);
})->with([
    'created 6 days before' => [6 * 86_400, true],
    'created more than 7 days before' => [7 * 86_400 + 60, false],
    'created 14 minutes after (clock skew)' => [-840, true],
    'created more than 15 minutes after' => [-960, false],
]);

it('takes the maximum delay from max_delay_days', function (mixed $days, int $createdDaysAgo, bool $valid) {
    $cp = genTimeCheckpoint(now()->startOfSecond()->subDays($createdDaysAgo));
    $anchor = genTimeAnchor(['max_delay_days' => $days]);

    expect($anchor->verify($cp, genTimeReceipt(genTimeToken($cp))))->toBe($valid);
})->with([
    '1 day, 2 days late' => [1, 2, false],
    '30 from env(), 20 days late' => ['30', 20, true],
    'zero means the default 7, 8 days late' => [0, 8, false],
    'text means the default 7, 6 days late' => ['a week', 6, true],
]);

it('reads the token time', function (string $text, ?int $expected) {
    expect(Rfc3161TimestampAnchor::parseTimeStamp($text))->toBe($expected);
})->with([
    'whole seconds' => ["Status info:\nTime stamp: Dec 15 09:29:50 2026 GMT\nAccuracy: 0x01 seconds\n", 1797326990],
    'fractions' => ["Time stamp: Dec 15 09:29:50.294 2026 GMT\n", 1797326990],
    'a padded day' => ["Time stamp: Dec  5 09:29:50 2026 GMT\n", 1796462990],
    'no time' => ["Status: Rejection.\n", null],
    'another zone' => ["Time stamp: Dec 15 09:29:50 2026 CET\n", null],
]);

it('refuses to anchor a checkpoint older than max_delay_days, without asking the TSA', function (mixed $days, int $ageDays) {
    // The token would never verify: it would look like tampering.
    Http::fake();
    $cp = genTimeCheckpoint(now()->startOfSecond()->subDays($ageDays)->subSecond());

    expect(fn () => genTimeAnchor(['max_delay_days' => $days])->anchor($cp))->toThrow(
        RuntimeException::class,
        "Checkpoint $cp->id was created more than $ageDays days ago, so a timestamp taken now would not verify (max_delay_days). If anchoring was down longer than that, raise max_delay_days and run chronicle:anchor:retry again.",
    );
    Http::assertNothingSent();
})->with([
    'the default 7 days' => [null, 7],
    '2 days' => [2, 2],
]);

it('anchors a checkpoint up to max_delay_days old', function () {
    $cp = genTimeCheckpoint(now()->startOfSecond()->subDays(7)->addMinute());
    Http::fake(['tsa.example.test' => Http::response(genTimeToken($cp))]);

    expect(genTimeAnchor()->anchor($cp)->proof)->not->toBeNull();
});
