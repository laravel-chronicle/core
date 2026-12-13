<?php

declare(strict_types=1);

namespace Chronicle\Doctor;

/**
 * What a check of `chronicle:doctor` found.
 */
enum DoctorStatus: string
{
    case Ok = 'ok';

    /** Doubtful. Fails the command with `--strict` only. */
    case Warning = 'warning';

    /** Broken. Fails the command. */
    case Failure = 'failure';

    /** Off, or could not be checked because of another failure. */
    case Skipped = 'skipped';
}
