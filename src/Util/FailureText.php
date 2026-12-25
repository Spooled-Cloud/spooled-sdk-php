<?php

declare(strict_types=1);

namespace Spooled\Util;

/**
 * Prepares the `error` text sent to `POST /jobs/{id}/fail` as the API stores it:
 * never empty, and cut at 4096 bytes.
 */
final class FailureText
{
    /** Longest message the API stores, in bytes of UTF-8. */
    public const MAX_LENGTH = 4096;

    /** Used when the handler failed without saying why. */
    public const DEFAULT_MESSAGE = 'Job failed';

    /** Unicode white space, which the API cuts off; PHP's trim() knows only the ASCII part. */
    private const SPACE = '[\x09-\x0D\x20\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+';

    private function __construct()
    {
    }

    /**
     * Return the message as the API will store it: never empty, valid UTF-8, at
     * most {@see self::MAX_LENGTH} bytes (cut on a character boundary, never
     * mid-way through a multi-byte sequence), and without NUL characters, which
     * the API's database cannot store. PHP puts one into the name of an
     * anonymous class.
     */
    public static function coerce(?string $text): string
    {
        $text = self::toValidUtf8(str_replace("\0", '', $text ?? ''));
        if (self::trim($text) === '') {
            return self::DEFAULT_MESSAGE;
        }

        return self::slice($text, self::MAX_LENGTH);
    }

    /**
     * Whether a job's stored error is this text. The API trims it and cuts a long one.
     */
    public static function isStoredAs(string $text, ?string $stored): bool
    {
        return $stored !== null && strncmp(self::trim($text), $stored, 1000) === 0;
    }

    private static function trim(string $text): string
    {
        return preg_replace('/^' . self::SPACE . '|' . self::SPACE . '$/uD', '', $text) ?? trim($text);
    }

    private static function toValidUtf8(string $text): string
    {
        // Invalid bytes (an upstream HTTP body, binary output) make json_encode
        // fail for the whole request, so the failure would never be recorded.
        if (preg_match('//u', $text) === 1) {
            return $text;
        }
        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $clean = function_exists('iconv') ? @iconv('UTF-8', 'UTF-8//IGNORE', $text) : false;

        return $clean !== false ? $clean : '';
    }

    /** At most $max bytes of valid UTF-8, ending with a whole character. */
    private static function slice(string $text, int $max): string
    {
        if (strlen($text) <= $max) {
            return $text;
        }
        // Step back over the continuation bytes of the character at the limit.
        while ($max > 0 && (ord($text[$max]) & 0xC0) === 0x80) {
            $max--;
        }

        return substr($text, 0, $max);
    }
}
