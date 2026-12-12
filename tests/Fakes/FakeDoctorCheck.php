<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes;

use Chronicle\Contracts\DoctorCheck;
use Chronicle\Doctor\DoctorResult;
use Closure;

final class FakeDoctorCheck implements DoctorCheck
{
    /**
     * @param  Closure(): iterable<DoctorResult>  $results
     */
    public function __construct(
        protected Closure $results,
        protected string $group = 'Adapter',
    ) {
        //
    }

    public function group(): string
    {
        return $this->group;
    }

    public function run(): iterable
    {
        return ($this->results)();
    }
}
