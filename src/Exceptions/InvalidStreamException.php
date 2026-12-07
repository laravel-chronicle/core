<?php

declare(strict_types=1);

namespace Chronicle\Exceptions;

use Chronicle\Contracts\StreamResolver;

/**
 * Thrown when a stream name is not valid, or a stream resolver returns one that is not.
 */
final class InvalidStreamException extends ChronicleException
{
    /**
     * Create an InvalidStreamException for a name that is not a string.
     *
     * @param  mixed  $value  The received value that was expected to be a string.
     */
    public static function mustBeString(mixed $value): self
    {
        return new self(sprintf(
            'Chronicle stream name must be a string, %s given.',
            get_debug_type($value),
        ));
    }

    /**
     * Create an InvalidStreamException for a name with characters outside the allowed set.
     */
    public static function invalidCharacters(string $stream): self
    {
        return new self(sprintf(
            'Chronicle stream name [%s] is not valid: use letters, digits and the characters ":", ".", "_" and "-" only.',
            $stream,
        ));
    }

    /**
     * Create an InvalidStreamException for a blank name.
     */
    public static function mustNotBeBlank(): self
    {
        return new self('Chronicle stream name must not be blank.');
    }

    /**
     * Create an InvalidStreamException for a name longer than the maximum.
     */
    public static function exceedsMaxLength(string $stream, int $maxLength): self
    {
        return new self(sprintf(
            'Chronicle stream name [%s] exceeds the maximum length of %d characters.',
            $stream,
            $maxLength,
        ));
    }

    /**
     * Create an InvalidStreamException for a stream resolver that cannot be used.
     */
    public static function invalidResolver(mixed $resolver): self
    {
        return new self(sprintf(
            'chronicle.streams.resolver must be a class name implementing %s, %s given.',
            StreamResolver::class,
            is_string($resolver) ? "[$resolver]" : get_debug_type($resolver),
        ));
    }
}
