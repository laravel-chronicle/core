<?php

declare(strict_types=1);

namespace Chronicle\Contracts;

use Chronicle\Doctor\DoctorResult;

/**
 * A check of the setup, run by `chronicle:doctor`.
 *
 * A package adds its own by tagging the class in its service provider:
 *
 *     $this->app->tag([KmsDoctorCheck::class], 'chronicle.doctor');
 *
 * Do the work in run(), not in the constructor: what run() throws is reported
 * as a failure of this check, and the other checks go on.
 */
interface DoctorCheck
{
    /**
     * The heading its results are printed under. Checks can share one, also
     * with a check of Chronicle itself, such as "Signing".
     */
    public function group(): string;

    /**
     * What it found, nothing when there is nothing to check. It must not
     * change anything.
     *
     * @return iterable<DoctorResult>
     */
    public function run(): iterable;
}
