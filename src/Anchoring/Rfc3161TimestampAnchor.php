<?php

declare(strict_types=1);

namespace Chronicle\Anchoring;

use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\AnchorProvider;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * RFC 3161 trusted-timestamp anchor. anchor() builds a TimeStampReq over the
 * checkpoint digest, POSTs it to the configured TSA, and stores the returned
 * TimeStampResp (base64) as proof. verify() validates that token OFFLINE with
 * `openssl ts -verify` against the configured TSA certificate - this applies the
 * RFC 3161 timestamping cert purpose + CA trust AND confirms the token's
 * messageImprint equals the checkpoint digest in one step. No cloud SDK, no
 * network on verify.
 *
 * verify() also reads the token's genTime, which the TSA signs, and fails
 * unless it is between 15 minutes before the checkpoint's created_at and
 * max_delay_days (default 7) after it. A TSA timestamps whatever it is sent,
 * so without it a rewrite re-signed later gets a fresh token that passes
 * (GHSA-hgxr-g4mm-6q99).
 *
 * Config keys (in chronicle.anchoring.providers.<name>):
 *    tsa_url         - the TSA to POST requests to (required)
 *    tsa_certificate - path to the TSA's CA certificate, PEM (required)
 *    max_delay_days  - how many days after its checkpoint a token may be
 *                      issued and still verify: a whole number above 0, an
 *                      int or a string of digits (optional, default 7)
 *
 * Why `openssl ts -verify` and not `openssl_cms_verify`: a TSA signing cert
 * carries `extendedKeyUsage = timeStamping`, which `openssl_cms_verify`'s default
 * S/MIME signing-purpose check rejects; the only override (OPENSSL_CMS_NOVERIFY)
 * skips ALL cert/CA trust, which is unacceptable for an anchor. The `ts` verb
 * applies the correct purpose.
 */
final class Rfc3161TimestampAnchor implements AnchorProvider
{
    protected const SHA256_OID = '2.16.840.1.101.3.4.2.1';

    /** How many days after its checkpoint a token may be issued, by default. */
    public const DEFAULT_MAX_DELAY_DAYS = 7;

    /**
     * How much earlier than its checkpoint a token may be dated: the app's
     * clock can run ahead of the TSA's. 15 minutes, as S3 allows.
     */
    protected const CLOCK_SKEW_SECONDS = 900;

    protected string $tsaUrl;

    protected string $tsaCertificatePath;

    protected int $maxDelayDays;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config)
    {
        $url = $config['tsa_url'] ?? null;
        $cert = $config['tsa_certificate'] ?? null;

        if (! is_string($url) || ! is_string($cert)) {
            throw new RuntimeException('Rfc3161TimestampAnchor requires string tsa_url and tsa_certificate config.');
        }

        $this->tsaUrl = $url;
        $this->tsaCertificatePath = $cert;

        $delay = $config['max_delay_days'] ?? null;

        if (is_string($delay) && ctype_digit($delay)) {
            $delay = (int) $delay;
        }

        $this->maxDelayDays = is_int($delay) && $delay > 0 ? $delay : self::DEFAULT_MAX_DELAY_DAYS;
    }

    /**
     * How many days after its checkpoint a token may be issued and still
     * verify, after the default.
     */
    public function maxDelayDays(): int
    {
        return $this->maxDelayDays;
    }

    public function name(): string
    {
        return 'rfc3161';
    }

    /**
     * @throws ConnectionException
     */
    public function anchor(Checkpoint $checkpoint): AnchorReceipt
    {
        // A token taken after the window never verifies, so it would look like
        // tampering. Refuse it: the anchor row stays failed.
        if (now()->getTimestamp() > $checkpoint->created_at->getTimestamp() + $this->maxDelayDays * 86_400) {
            throw new RuntimeException("Checkpoint $checkpoint->id was created more than $this->maxDelayDays days ago, so a timestamp taken now would not verify (max_delay_days). If anchoring was down longer than that, raise max_delay_days and run chronicle:anchor:retry again.");
        }

        $digest = hex2bin(CheckpointDigest::for($checkpoint));
        if ($digest === false) {
            throw new RuntimeException('Invalid checkpoint digest.');
        }

        $request = $this->buildRequest($digest);

        $response = Http::withBody($request, 'application/timestamp-query')
            ->post($this->tsaUrl);

        if (! $response->successful()) {
            throw new RuntimeException("TSA request failed with status {$response->status()}.");
        }

        return new AnchorReceipt(
            provider: $this->name(),
            reference: $this->tsaUrl,
            proof: base64_encode($response->body()),
            anchoredAt: now()->toImmutable(),
        );
    }

    public function verify(Checkpoint $checkpoint, AnchorReceipt $receipt): bool
    {
        if ($receipt->proof === null) {
            return false;
        }

        $token = base64_decode($receipt->proof, true);
        if ($token === false) {
            return false;
        }

        $digest = hex2bin(CheckpointDigest::for($checkpoint));
        if ($digest === false) {
            return false;
        }

        $caPem = @file_get_contents($this->tsaCertificatePath);
        if ($caPem === false) {
            return false;
        }

        if (! $this->verifyTimestampToken($token, $digest, $caPem)) {
            return false;
        }

        // The time is part of what the TSA signed, so read it only now.
        $issued = $this->timestampTime($token);
        $created = $checkpoint->created_at->getTimestamp();

        return $issued !== null
            && $issued >= $created - self::CLOCK_SKEW_SECONDS
            && $issued <= $created + $this->maxDelayDays * 86_400;
    }

    /**
     * When the TSA issued the token (its genTime), as a Unix time, or null
     * when it can't be read. Read the time only of a token that verified.
     *
     * @param  string  $token  raw TimeStampResp bytes
     */
    public function timestampTime(string $token): ?int
    {
        $tokenFile = $this->tempFile($token);

        try {
            $process = new Process(['openssl', 'ts', '-reply', '-in', $tokenFile, '-text']);
            $process->run();

            return $process->isSuccessful() ? self::parseTimeStamp($process->getOutput()) : null;
        } finally {
            @unlink($tokenFile);
        }
    }

    /**
     * The "Time stamp:" line of `openssl ts -reply -text`, such as
     * "Dec 15 09:29:50.294 2026 GMT", as a Unix time. Fractions of a second
     * are dropped. Null without such a line in GMT.
     *
     * @internal
     */
    public static function parseTimeStamp(string $text): ?int
    {
        if (preg_match('/^Time stamp: (\w{3}) +(\d{1,2}) (\d{2}:\d{2}:\d{2})(?:\.\d+)? (\d{4}) GMT$/m', $text, $m) !== 1) {
            return null;
        }

        $time = DateTimeImmutable::createFromFormat('!M j H:i:s Y', "$m[1] $m[2] $m[3] $m[4]", new DateTimeZone('UTC'));

        return $time === false ? null : $time->getTimestamp();
    }

    /**
     * Verify a TimeStampResp (or bare token) offline against $caPem and confirm
     * its messageImprint equals $digest, via `openssl ts -verify`. Isolated so
     * the crypto strategy stays swappable.
     *
     * @param  string  $token  raw TimeStampResp bytes (as returned by the TSA)
     * @param  string  $digest  raw 32-byte checkpoint digest the token must cover
     * @param  string  $caPem  trusted TSA CA certificate(s), PEM
     */
    public function verifyTimestampToken(string $token, string $digest, string $caPem): bool
    {
        $tokenFile = $this->tempFile($token);
        $caFile = $this->tempFile($caPem);

        try {
            // `-digest <hex>` makes `ts -verify` re-check messageImprint == digest;
            // CA trust + the timeStamping cert purpose are applied automatically.
            $process = new Process([
                'openssl', 'ts', '-verify',
                '-digest', bin2hex($digest),
                '-in', $tokenFile,
                '-CAfile', $caFile,
            ]);
            $process->run();

            return $process->isSuccessful();
        } finally {
            @unlink($tokenFile);
            @unlink($caFile);
        }
    }

    protected function buildRequest(string $digest): string
    {
        // TimeStampReq ::= SEQUENCE { version INTEGER(1), messageImprint, certReq BOOLEAN }
        $messageImprint = Asn1::sequence(
            Asn1::sequence(Asn1::oid(self::SHA256_OID), Asn1::null()),
            Asn1::octetString($digest),
        );

        return Asn1::sequence(
            Asn1::integer(1),
            $messageImprint,
            Asn1::boolean(true),
        );
    }

    protected function tempFile(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'chr-tsa-');
        file_put_contents($path, $contents);

        return $path;
    }
}
