<?php

declare(strict_types=1);

namespace Chronicle\Reports;

/**
 * The outcome of one check of a compliance report.
 */
readonly class ReportCheck
{
    /**
     * @param  bool|null  $passed  null when it could not be checked
     * @param  string|null  $detail  may hold text from the report, which is not to be trusted
     */
    public function __construct(
        public ReportCheckType $type,
        public ?bool $passed,
        public ?string $detail = null,
    ) {
        //
    }
}
