<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Reports\ComplianceReport;
use Chronicle\Streams\StreamName;
use Illuminate\Support\Carbon;

/**
 * A report an application extended to show more of the dates than is signed.
 */
class PreciseComplianceReport extends ComplianceReport
{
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
        return str_replace('<h1>', "<p>{$generatedAt->format('H:i:s.v e')}, from {$from?->format('e')}</p><h1>", parent::renderHtml(
            $entryCount, $chainHead, $firstEntryId, $lastEntryId, $signedData, $reportHash,
            $signature, $algorithm, $keyId, $generatedAt, $from, $to, $stream,
        ));
    }
}
