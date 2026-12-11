<?php

declare(strict_types=1);

namespace Chronicle\Streams;

use RuntimeException;

/**
 * A streams migration ran while an entry was being written the way the schema
 * before it expected. StreamSchema::writing() catches it and writes the entry
 * again on the schema as it is now.
 *
 * @internal
 */
final class StreamSchemaChanged extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The Chronicle streams schema changed while an entry was being written.');
    }
}
