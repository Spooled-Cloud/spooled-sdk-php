<?php

declare(strict_types=1);

namespace Spooled\Util;

use Spooled\Errors\ValidationError;

/**
 * Puts ids and names into the path of a request.
 *
 * An id that comes from outside (`$client->jobs->cancel($_POST['job_id'])`)
 * used to go into the path as it was, so `../queues/orders?delete_jobs=true#`
 * reached another endpoint with the application's own key. Every id and name
 * in a path goes through here.
 *
 * @internal
 */
final class PathSegment
{
    /**
     * Never part of an id the API issues or accepts. Escaping them is not
     * enough: a proxy may decode `%2F` or `%2e%2e` again before it routes.
     */
    private const NOT_IN_AN_ID = '~[/\\\\?#%\x00-\x1F\x7F]~';

    private function __construct()
    {
    }

    /**
     * Check an id the API issued and escape it as one path segment.
     *
     * @throws ValidationError when the id could name another route
     */
    public static function id(string $id, string $what): string
    {
        if (preg_match(self::NOT_IN_AN_ID, $id) === 1) {
            throw self::refused($what, 'it must not contain a slash, a backslash, ?, #, % or a control character');
        }

        return self::name($id, $what);
    }

    /**
     * Escape a name the caller chose (a queue name) as one path segment.
     *
     * The API decides which names exist, so any character is escaped, not
     * refused. An empty name, `.` and `..` have no escaped form: URL parsers
     * drop them.
     *
     * @throws ValidationError when the name cannot be a path segment
     */
    public static function name(string $name, string $what): string
    {
        if ($name === '') {
            throw self::refused($what, 'it must not be empty');
        }
        if ($name === '.' || $name === '..') {
            throw self::refused($what, 'it must not be "." or ".."');
        }

        return rawurlencode($name);
    }

    /**
     * The value stays out of the message: it may come from an end user, and
     * error messages end up in responses and logs.
     */
    private static function refused(string $what, string $rule): ValidationError
    {
        return new ValidationError(
            "Invalid {$what}: {$rule}",
            'INVALID_PATH_PARAMETER',
            ['parameter' => $what],
            statusCode: 400,
        );
    }
}
