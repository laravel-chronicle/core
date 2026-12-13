<?php

declare(strict_types=1);

namespace Chronicle\Doctor;

use Chronicle\Contracts\DoctorCheck;
use Chronicle\Doctor\Checks\AnchoringCheck;
use Chronicle\Doctor\Checks\CheckpointsCheck;
use Chronicle\Doctor\Checks\DatabaseCheck;
use Chronicle\Doctor\Checks\EncryptionCheck;
use Chronicle\Doctor\Checks\SigningCheck;
use Chronicle\Doctor\Checks\VerificationCheck;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs the checks of `chronicle:doctor`: those of Chronicle, then those that
 * packages tagged `chronicle.doctor`. Each is run on its own, so a check that
 * throws is one failure and the others still run.
 */
final readonly class Doctor
{
    public const TAG = 'chronicle.doctor';

    /**
     * The checks of Chronicle, by their group.
     *
     * @var array<string, class-string<DoctorCheck>>
     */
    public const CHECKS = [
        'Database' => DatabaseCheck::class,
        'Signing' => SigningCheck::class,
        'Checkpoints' => CheckpointsCheck::class,
        'Verification' => VerificationCheck::class,
        'Anchoring' => AnchoringCheck::class,
        'Encryption' => EncryptionCheck::class,
    ];

    protected const OTHER = 'Other checks';

    /**
     * @param  array<string, class-string<DoctorCheck>>  $checks
     */
    public function __construct(
        protected Container $container,
        protected array $checks = self::CHECKS,
    ) {
        //
    }

    /**
     * @param  int  $maxAgeDays  How long an entry may wait for a checkpoint or a verification
     * @return array<string, list<DoctorResult>> By group
     */
    public function run(int $maxAgeDays = 7): array
    {
        $results = [];
        $schema = new LedgerSchema;

        foreach ($this->checks as $group => $class) {
            $this->collect($results, $group, fn (): mixed => $this->container->make($class, [
                'schema' => $schema,
                'maxAgeDays' => $maxAgeDays,
            ]));
        }

        try {
            foreach ($this->container->tagged(self::TAG) as $check) {
                $this->collect($results, null, fn (): mixed => $check);
            }
        } catch (Throwable $e) {
            // The container builds them one by one and stops at the first it cannot.
            $results[self::OTHER][] = DoctorResult::failure(
                'A check could not be loaded, and those after it did not run: '.$this->describe($e)
            );
        }

        return $results;
    }

    /**
     * @param  array<string, list<DoctorResult>>  $results
     * @param  string|null  $group  Null to ask the check
     * @param  callable(): mixed  $build
     */
    protected function collect(array &$results, ?string $group, callable $build): void
    {
        try {
            $check = $build();

            if (! $check instanceof DoctorCheck) {
                $results[$group ?? self::OTHER][] = DoctorResult::failure(sprintf(
                    '%s is tagged %s but does not implement %s',
                    get_debug_type($check),
                    self::TAG,
                    DoctorCheck::class,
                ));

                return;
            }

            $group ??= $check->group();

            foreach ($this->resultsOf($check) as $result) {
                $results[$group][] = $result instanceof DoctorResult ? $result : DoctorResult::failure(sprintf(
                    '%s returned %s instead of a DoctorResult',
                    $check::class,
                    get_debug_type($result),
                ));
            }
        } catch (Throwable $e) {
            $results[$group ?? self::OTHER][] = DoctorResult::failure('The check stopped: '.$this->describe($e));
        }
    }

    /**
     * Typed as what a check of another package can really return.
     *
     * @return iterable<mixed>
     */
    protected function resultsOf(DoctorCheck $check): iterable
    {
        return $check->run();
    }

    protected function describe(Throwable $e): string
    {
        return class_basename($e).': '.self::reason($e);
    }

    /**
     * What went wrong, for one line: the message of a QueryException goes on
     * with the whole query, and PostgreSQL quotes it on a line of its own.
     *
     * @internal
     */
    public static function reason(Throwable $e): string
    {
        return $e instanceof QueryException
            ? Str::before(($e->getPrevious() ?? $e)->getMessage(), "\n")
            : $e->getMessage();
    }
}
