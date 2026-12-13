<?php

declare(strict_types=1);

namespace Chronicle\Doctor\Checks;

use Chronicle\Contracts\DoctorCheck;
use Chronicle\Doctor\Doctor;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\LedgerSchema;
use Throwable;

/**
 * Whether the migrations of this version ran.
 *
 * @internal
 */
final readonly class DatabaseCheck implements DoctorCheck
{
    public function __construct(
        protected LedgerSchema $schema,
    ) {
        //
    }

    public function group(): string
    {
        return 'Database';
    }

    public function run(): iterable
    {
        try {
            $missing = $this->schema->missing();
        } catch (Throwable $e) {
            return [DoctorResult::failure(
                "The database can't be read: ".Doctor::reason($e),
                'Check CHRONICLE_DB_CONNECTION and that connection in config/database.php.',
            )];
        }

        if ($missing !== []) {
            return [DoctorResult::failure(
                'Missing: '.implode('; ', $missing),
                'Run php artisan chronicle:install --migrate. If the tables exist elsewhere, check CHRONICLE_DB_CONNECTION and chronicle.tables.',
            )];
        }

        return [DoctorResult::ok('All tables and columns are there')];
    }
}
