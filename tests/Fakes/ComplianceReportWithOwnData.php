<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Carbon\CarbonInterface;
use Chronicle\Reports\ComplianceReport;
use Chronicle\Streams\StreamName;
use Illuminate\Support\Carbon;

/**
 * A report an application extended to sign data of its own.
 */
class ComplianceReportWithOwnData extends ComplianceReport
{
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
        return (string) json_encode(['at' => $generatedAt->format('U.v'), 'entries' => $entryCount]);
    }
}
