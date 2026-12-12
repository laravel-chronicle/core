<?php

declare(strict_types=1);

namespace Chronicle\Reports;

/**
 * Immutable result of verifying a compliance report.
 */
readonly class ReportVerificationResult
{
    /**
     * @param  list<ReportCheck>  $checks
     */
    public function __construct(
        public array $checks,
    ) {
        //
    }

    /**
     * Whether every check passed. One that could not be done is not a pass.
     */
    public function isValid(): bool
    {
        foreach ($this->checks as $check) {
            if ($check->passed !== true) {
                return false;
            }
        }

        return $this->checks !== [];
    }

    public function check(ReportCheckType $type): ?ReportCheck
    {
        foreach ($this->checks as $check) {
            if ($check->type === $type) {
                return $check;
            }
        }

        return null;
    }
}
