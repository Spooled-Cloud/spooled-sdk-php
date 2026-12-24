<?php

declare(strict_types=1);

/**
 * Shared by the examples: loads the SDK and reads the settings.
 *
 * There is no default address, so that no example talks to the hosted service
 * unless you say so:
 *
 *   API_KEY=sp_test_... BASE_URL=http://localhost:8080 php examples/basic-usage.php
 *   API_KEY=sp_live_... BASE_URL=https://api.spooled.cloud php examples/basic-usage.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

function setting(string $name, string $example): string
{
    $value = getenv($name);
    if ($value === false || trim($value) === '') {
        fwrite(STDERR, "Set {$name}, for example {$name}={$example}\n");
        exit(2);
    }

    return trim($value);
}

function apiKey(): string
{
    return setting('API_KEY', 'sp_test_...');
}

function baseUrl(): string
{
    return setting('BASE_URL', 'http://localhost:8080 (or https://api.spooled.cloud)');
}
