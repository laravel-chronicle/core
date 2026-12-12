<?php

declare(strict_types=1);

namespace Chronicle\Reports;

/**
 * What ReportVerifier checks in a compliance report.
 */
enum ReportCheckType: string
{
    /** The file can be read and is a compliance report. */
    case File = 'file';

    /** The report hash is the SHA-256 of the signed data. */
    case ReportHash = 'report_hash';

    /** The values in the table are those of the signed data. */
    case Values = 'values';

    /** A key of the key ring signed the report hash. */
    case Signature = 'signature';

    /** The rest of the page is as Chronicle renders it. */
    case Page = 'page';

    /** The report shows its signed data. Those from before 1.17.0 don't. */
    case SignedData = 'signed_data';
}
