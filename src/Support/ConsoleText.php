<?php

declare(strict_types=1);

namespace Chronicle\Support;

use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Text Chronicle did not write itself, for example from a file or an exception.
 *
 * @internal
 */
final class ConsoleText
{
    /**
     * The text so that it cannot color the output or add lines to it.
     */
    public static function plain(string $text): string
    {
        $text = (string) preg_replace('/\p{C}/u', '?', mb_scrub($text, 'UTF-8'));

        return OutputFormatter::escape((string) preg_replace('/\p{Z}+/u', ' ', $text));
    }
}
