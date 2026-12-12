<?php

declare(strict_types=1);

namespace Chronicle\Support;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Reads an on/off setting that usually comes from the environment.
 *
 * `env()` turns `true` and `false` into booleans but leaves `1`, `0`, `on` and
 * an empty value as text, which `Config::boolean()` refuses.
 */
final class ConfigFlag
{
    /**
     * Whether the setting is on. Missing and empty count as off.
     *
     * @throws InvalidArgumentException when the value is neither on nor off
     */
    public static function enabled(string $key): bool
    {
        $value = Config::get($key);
        $enabled = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($enabled === null) {
            throw new InvalidArgumentException(sprintf(
                'Chronicle: [%s] must be true or false, [%s] given.',
                $key,
                is_scalar($value) ? (string) $value : get_debug_type($value),
            ));
        }

        return $enabled;
    }
}
