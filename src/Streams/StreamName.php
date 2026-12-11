<?php

declare(strict_types=1);

namespace Chronicle\Streams;

use Chronicle\Exceptions\InvalidStreamException;

/**
 * Validation and constants for stream names.
 *
 * A stream is an independent hash chain inside one ledger. Entries written
 * without a stream belong to the `default` stream, the single chain every
 * ledger had before streams existed.
 */
final class StreamName
{
    /**
     * The stream of every entry written without naming one. Its genesis and
     * hash inputs are exactly those of a ledger that predates streams.
     */
    public const DEFAULT = 'default';

    /**
     * The longest stream name, matching the width of the `stream` column.
     */
    public const MAX_LENGTH = 100;

    /**
     * Validate a stream name and return it unchanged.
     *
     * @throws InvalidStreamException
     */
    public static function validate(mixed $stream): string
    {
        if (! is_string($stream)) {
            throw InvalidStreamException::mustBeString($stream);
        }

        if ($stream === '') {
            throw InvalidStreamException::mustNotBeBlank();
        }

        if (strlen($stream) > self::MAX_LENGTH) {
            throw InvalidStreamException::exceedsMaxLength($stream, self::MAX_LENGTH);
        }

        if (preg_match('/\A[A-Za-z0-9:._-]+\z/', $stream) !== 1) {
            throw InvalidStreamException::invalidCharacters($stream);
        }

        return $stream;
    }

    /**
     * Validate a stream name, treating null as the default stream.
     *
     * @throws InvalidStreamException
     */
    public static function normalize(mixed $stream): string
    {
        return $stream === null ? self::DEFAULT : self::validate($stream);
    }

    public static function isDefault(string $stream): bool
    {
        return $stream === self::DEFAULT;
    }
}
