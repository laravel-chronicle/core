<?php

declare(strict_types=1);

namespace Chronicle\Reports;

use Carbon\CarbonInterface;
use Chronicle\Entry\Entry;
use Chronicle\Exceptions\SigningKeyUnusableException;
use Chronicle\Exceptions\UnknownSigningKeyException;
use Chronicle\Facades\Chronicle;
use Chronicle\Signing\KeyRing;
use Chronicle\Streams\StreamName;
use Chronicle\Streams\StreamSchema;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Generates a signed compliance report summarizing ledger integrity and coverage.
 *
 * A report covers one stream: the default stream, the whole ledger of an
 * application without streams, unless another is given. The report of any
 * other stream names it in the signed data.
 */
class ComplianceReport
{
    public function __construct(
        protected KeyRing $keyRing,
    ) {
        //
    }

    public function generate(
        string $path,
        ?CarbonInterface $from = null,
        ?CarbonInterface $to = null,
        string $stream = StreamName::DEFAULT,
    ): ComplianceReportResult {
        StreamName::validate($stream);
        StreamSchema::assertReadable();

        $generatedAt = Carbon::now('UTC');

        [$entryCount, $chainHead, $firstEntryId, $lastEntryId] = $this->collectStats($from, $to, $stream);

        $signedData = $this->canonicalReportData(
            $generatedAt, $entryCount, $firstEntryId, $lastEntryId, $chainHead, $from, $to, $stream
        );
        $reportHash = hash('sha256', $signedData);

        $signer = $this->keyRing->active();
        $signature = $signer->sign($reportHash);
        $algorithm = $signer->algorithm();
        $keyId = $signer->keyId();

        $fromCarbon = $from instanceof Carbon ? $from : ($from !== null ? Carbon::instance($from) : null);
        $toCarbon = $to instanceof Carbon ? $to : ($to !== null ? Carbon::instance($to) : null);

        $html = $this->renderHtml(
            entryCount: $entryCount,
            chainHead: $chainHead,
            firstEntryId: $firstEntryId,
            lastEntryId: $lastEntryId,
            signedData: $signedData,
            reportHash: $reportHash,
            signature: $signature,
            algorithm: $algorithm,
            keyId: $keyId,
            generatedAt: $generatedAt,
            from: $fromCarbon,
            to: $toCarbon,
            stream: $stream,
        );

        $result = new ComplianceReportResult(
            entryCount: $entryCount,
            chainHead: $chainHead,
            reportHash: $reportHash,
            signature: $signature,
            algorithm: $algorithm,
            keyId: $keyId,
            generatedAt: $generatedAt,
            from: $fromCarbon,
            to: $toCarbon,
            html: $html,
            stream: $stream,
        );

        if (file_put_contents($path, $html) === false) {
            throw new RuntimeException("Chronicle: failed to write compliance report to [$path].");
        }

        return $result;
    }

    /**
     * The page of a report again, from the data that is signed. ReportVerifier
     * compares it with the file, so it has to be the page generate() wrote.
     *
     * A class that signs other data has to override this method as well.
     *
     * @throws InvalidArgumentException when the data is not that of a report
     */
    public function render(string $signedData, string $signature, string $algorithm, ?string $keyId): string
    {
        $data = json_decode($signedData, true);

        if (! is_array($data)) {
            throw new InvalidArgumentException('The signed data of the report is not a JSON object.');
        }

        $entryCount = $data['entry_count'] ?? null;
        $generatedAt = $this->signedDate($data, 'generated_at');

        if (! is_int($entryCount) || $generatedAt === null) {
            throw new InvalidArgumentException('The signed data of the report has no entry count or date.');
        }

        return $this->renderHtml(
            entryCount: $entryCount,
            chainHead: $this->signedString($data, 'chain_head'),
            firstEntryId: $this->signedString($data, 'first_entry_id'),
            lastEntryId: $this->signedString($data, 'last_entry_id'),
            signedData: $signedData,
            reportHash: hash('sha256', $signedData),
            signature: $signature,
            algorithm: $algorithm,
            keyId: $keyId,
            generatedAt: $generatedAt->setTimezone('UTC'),
            from: $this->signedDate($data, 'from'),
            to: $this->signedDate($data, 'to'),
            stream: array_key_exists('stream', $data) ? (string) $this->signedString($data, 'stream') : StreamName::DEFAULT,
        );
    }

    /**
     * @param  array<mixed>  $data
     */
    private function signedString(array $data, string $key): ?string
    {
        $value = array_key_exists($key, $data) ? $data[$key] : false;

        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException("The signed data of the report has no valid [$key].");
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $data
     */
    private function signedDate(array $data, string $key): ?Carbon
    {
        $value = $this->signedString($data, $key);

        if ($value === null) {
            return null;
        }

        // Only the format it is written in: Carbon would also take "yesterday".
        $date = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value);

        if ($date === false) {
            throw new InvalidArgumentException("The signed data of the report has no valid [$key].");
        }

        return Carbon::instance($date);
    }

    public function verify(
        string $reportHash,
        string $signature,
        string $algorithm,
        ?string $keyId
    ): bool {
        try {
            return SigningKeyUnusableException::verifying($this->keyRing->resolve($algorithm, $keyId), $reportHash, $signature);
        } catch (UnknownSigningKeyException|SigningKeyUnusableException) {
            return false;
        }
    }

    /**
     * @return array{int, ?string, ?string, ?string}
     */
    protected function collectStats(?CarbonInterface $from, ?CarbonInterface $to, string $stream = StreamName::DEFAULT): array
    {
        $query = Chronicle::newEntryQuery()->where('stream', $stream);

        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('created_at', '<=', $to);
        }

        // The chain is in the order of the sequence, not of the ids: an entry
        // that was queued first can be stored after a later one.
        /** @var object{entry_count: int|string, first_sequence: int|string|null, last_sequence: int|string|null} $bounds */
        $bounds = (clone $query)
            ->toBase()
            ->selectRaw('COUNT(*) as entry_count, MIN(sequence) as first_sequence, MAX(sequence) as last_sequence')
            ->first();

        $at = fn (int|string|null $sequence): ?Entry => $sequence === null
            ? null
            : Chronicle::newEntryQuery()->where('stream', $stream)->where('sequence', $sequence)->first(['id', 'chain_hash']);

        $first = $at($bounds->first_sequence);
        $last = $at($bounds->last_sequence);

        return [(int) $bounds->entry_count, $last?->chain_hash, $first?->id, $last?->id];
    }

    /**
     * The exact JSON the report hash is computed over. It is shown in the
     * report so an auditor can recompute the hash with standard tools.
     */
    protected function canonicalReportData(
        Carbon $generatedAt,
        int $entryCount,
        ?string $firstEntryId,
        ?string $lastEntryId,
        ?string $chainHead,
        ?CarbonInterface $from,
        ?CarbonInterface $to,
        string $stream = StreamName::DEFAULT,
    ): string {
        try {
            return json_encode([
                'generated_at' => $generatedAt->toIso8601String(),
                'entry_count' => $entryCount,
                'first_entry_id' => $firstEntryId,
                'last_entry_id' => $lastEntryId,
                'chain_head' => $chainHead,
                'from' => $from?->toIso8601String(),
                'to' => $to?->toIso8601String(),
                // The default stream's data is what reports always signed.
                ...(StreamName::isDefault($stream) ? [] : ['stream' => $stream]),
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Chronicle: failed to encode compliance report data.', 0, $e);
        }
    }

    /**
     * A class with a page of its own can have it verified when the page shows
     * nothing but these values, with dates no finer than a second and zones as
     * offsets, and keeps three things as they are here: the rows of the table,
     * the signed data and the signature block. Reports made with an earlier
     * layout don't verify with a new one.
     */
    protected function renderHtml(
        int $entryCount,
        ?string $chainHead,
        ?string $firstEntryId,
        ?string $lastEntryId,
        string $signedData,
        string $reportHash,
        string $signature,
        string $algorithm,
        ?string $keyId,
        Carbon $generatedAt,
        ?Carbon $from,
        ?Carbon $to,
        string $stream = StreamName::DEFAULT,
    ): string {
        $e = fn (int|string|null $value): string => htmlspecialchars((string) ($value ?? '-'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $period = $from !== null || $to !== null
            ? $e($from?->toDateString() ?? '∞').' – '.$e($to?->toDateString() ?? '∞')
            : 'All entries';

        $chainHeadHtml = $chainHead !== null ? $e($chainHead) : '<em>empty ledger</em>';

        $streamRow = StreamName::isDefault($stream)
            ? ''
            : "\n        <tr><th class=\"label\">Stream</th><td>{$e($stream)}</td></tr>";

        return <<<HTML
    <!DOCTYPE html>
    <html lang="en">
    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Chronicle Compliance Report</title>
      <style>
        body { font-family: system-ui, sans-serif; max-width: 860px; margin: 40px auto; padding: 0 20px; color: #1a1a1a; }
        h1 { font-size: 1.4rem; border-bottom: 2px solid #1a1a1a; padding-bottom: 8px; }
        table { width: 100%; border-collapse: collapse; margin-top: 24px; }
        th { text-align: left; width: 200px; padding: 10px 12px; background: #f5f5f5; font-weight: 600; vertical-align: top; }
        td { padding: 10px 12px; word-break: break-all; font-family: monospace; font-size: 0.85rem; }
        tr { border-bottom: 1px solid #e0e0e0; }
        .label { font-family: system-ui, sans-serif; font-size: 0.9rem; }
        .sig-block { margin-top: 32px; padding: 16px; background: #f9f9f9; border: 1px solid #ddd; border-radius: 4px; font-size: 0.75rem; color: #555; }
        .sig-block strong { color: #1a1a1a; display: block; margin-bottom: 8px; }
        .sig-block pre { margin: 8px 0 0; white-space: pre-wrap; word-break: break-all; font-size: 0.8rem; color: #1a1a1a; }
        @media print { body { margin: 20px; } }
      </style>
    </head>
    <body>
      <h1>Chronicle Compliance Report</h1>
      <table>
        <tr><th class="label">Generated</th><td>{$e($generatedAt->toIso8601String())}</td></tr>
        <tr><th class="label">Period</th><td>$period</td></tr>$streamRow
        <tr><th class="label">Entry count</th><td>{$e($entryCount)}</td></tr>
        <tr><th class="label">Chain head</th><td>$chainHeadHtml</td></tr>
        <tr><th class="label">First entry</th><td>{$e($firstEntryId)}</td></tr>
        <tr><th class="label">Last entry</th><td>{$e($lastEntryId)}</td></tr>
        <tr><th class="label">Report hash (SHA-256)</th><td>{$e($reportHash)}</td></tr>
      </table>
      <div class="sig-block">
        <strong>Signed data</strong>
        <div>The report hash is the SHA-256 of this exact text, and the signature covers the report hash.</div>
        <pre id="signed-data">{$e($signedData)}</pre>
      </div>
      <div class="sig-block">
        <strong>Signature block</strong>
        <div><b>Algorithm:</b> {$e($algorithm)}</div>
        <div><b>Key ID:</b> {$e($keyId)}</div>
        <div style="margin-top:8px;word-break:break-all;"><b>Signature:</b> {$e($signature)}</div>
      </div>
    </body>
    </html>
    HTML;
    }
}
