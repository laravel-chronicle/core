<?php

declare(strict_types=1);

namespace Chronicle\Doctor;

/**
 * One line of `chronicle:doctor`. Never put key material in the message.
 */
final readonly class DoctorResult
{
    /**
     * @param  string|null  $fix  One sentence on how to fix it
     */
    private function __construct(
        public DoctorStatus $status,
        public string $message,
        public ?string $fix = null,
    ) {
        //
    }

    public static function ok(string $message): self
    {
        return new self(DoctorStatus::Ok, $message);
    }

    public static function warning(string $message, ?string $fix = null): self
    {
        return new self(DoctorStatus::Warning, $message, $fix);
    }

    public static function failure(string $message, ?string $fix = null): self
    {
        return new self(DoctorStatus::Failure, $message, $fix);
    }

    public static function skipped(string $message): self
    {
        return new self(DoctorStatus::Skipped, $message);
    }
}
