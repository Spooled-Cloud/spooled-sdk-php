<?php

declare(strict_types=1);

namespace Spooled\Util;

/**
 * The address that `/api/v1/...` is added to.
 *
 * @internal
 */
final class BaseUrl
{
    private function __construct()
    {
    }

    /**
     * The URL without slashes at the end, and without an `/api` or `/api/v1` that
     * the client adds itself. A path before that (a proxy prefix) is kept.
     */
    public static function root(string $url): string
    {
        return rtrim(preg_replace('~/+api(?:/+v1)?/*$~i', '', trim($url)) ?? $url, '/');
    }
}
