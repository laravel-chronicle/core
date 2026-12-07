<?php

declare(strict_types=1);

namespace Chronicle\Tests\Fakes\Streams;

use Chronicle\Contracts\StreamResolver;

/**
 * Resolves the stream from the entry's subject_id prefix: "tenant-7:order-1"
 * is appended to stream "tenant:7". Anything else goes to the default stream.
 */
final class TenantStreamResolver implements StreamResolver
{
    public static ?string $current = null;

    /** @var array<string, mixed>|null */
    public static ?array $seen = null;

    public function resolve(array $entry): ?string
    {
        self::$seen = $entry;

        if (self::$current !== null) {
            return self::$current;
        }

        $subject = $entry['subject_id'] ?? null;

        if (is_string($subject) && preg_match('/^tenant-(\d+):/', $subject, $matches) === 1) {
            return 'tenant:'.$matches[1];
        }

        return null;
    }
}
