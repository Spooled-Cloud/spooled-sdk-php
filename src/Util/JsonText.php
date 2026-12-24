<?php

declare(strict_types=1);

namespace Spooled\Util;

/**
 * Helpers for JSON values on their way to the API.
 *
 * @internal
 */
final class JsonText
{
    private function __construct()
    {
    }

    /**
     * The value without NUL characters in its strings and keys. The API's
     * database cannot store them: servers up to 0.1.131 answer 500, so the
     * finished job was never acknowledged and ran again.
     */
    public static function withoutNul(mixed $value): mixed
    {
        $json = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($json) || !str_contains($json, '\u0000')) {
            return $value;
        }

        // Not after an odd number of backslashes: `\\u0000` in JSON is the text \u0000.
        $clean = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)\\\\u0000/', '$1', $json);

        return is_string($clean) && $clean !== $json ? json_decode($clean) : $value;
    }

    /**
     * Whether two values are the same JSON, whatever the order of keys (the API
     * does not keep it).
     */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::canonical($a) === self::canonical($b);
    }

    private static function canonical(mixed $value): string|false
    {
        $sorted = static function (mixed $value) use (&$sorted): mixed {
            if (!is_array($value)) {
                return $value;
            }
            if (!array_is_list($value)) {
                ksort($value);
            }

            return array_map($sorted, $value);
        };

        return json_encode($sorted(json_decode((string) json_encode($value), true)));
    }
}
