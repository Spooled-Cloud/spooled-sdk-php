<?php

declare(strict_types=1);

/**
 * Error handling example for the Spooled PHP SDK.
 *
 * Every error of the API or the connection is a SpooledError. The client retries
 * what is worth retrying (network errors, timeouts, 408, 429, 5xx) by itself, so
 * an exception means: not now, or not like this.
 */

require_once __DIR__ . '/bootstrap.php';

use Spooled\Config\CircuitBreakerConfig;
use Spooled\Config\ClientOptions;
use Spooled\Config\RetryConfig;
use Spooled\Errors\AuthenticationError;
use Spooled\Errors\CircuitBreakerOpenError;
use Spooled\Errors\ConflictError;
use Spooled\Errors\NetworkError;
use Spooled\Errors\NotFoundError;
use Spooled\Errors\RateLimitError;
use Spooled\Errors\SpooledError;
use Spooled\Errors\TimeoutError;
use Spooled\Errors\ValidationError;
use Spooled\SpooledClient;

$client = new SpooledClient(new ClientOptions(apiKey: apiKey(), baseUrl: baseUrl()));

echo "1. A wrong API key\n";

try {
    (new SpooledClient(new ClientOptions(apiKey: 'sp_test_wrong', baseUrl: baseUrl())))->jobs->list();
} catch (AuthenticationError $e) {
    echo "   AuthenticationError, HTTP {$e->statusCode}: {$e->getMessage()}\n";
}

echo "\n2. Something that does not exist\n";

try {
    $client->jobs->get('00000000-0000-0000-0000-000000000000');
} catch (NotFoundError $e) {
    echo "   NotFoundError, code {$e->errorCode}: {$e->getMessage()}\n";
}

echo "\n3. Invalid input\n";

try {
    $client->jobs->create(['queue' => 'example-queue', 'payload' => ['a' => 1], 'priority' => 1000]);
} catch (ValidationError $e) {
    echo "   ValidationError: {$e->getMessage()}\n";
    foreach ($e->getFieldErrors() as $field => $messages) {
        echo "   - {$field}: " . implode(', ', $messages) . "\n";
    }
}

echo "\n4. The same job twice\n";
$params = ['queue' => 'example-queue', 'payload' => ['a' => 1], 'idempotencyKey' => 'example-' . bin2hex(random_bytes(8))];
$first = $client->jobs->create($params);
$second = $client->jobs->create($params);
echo '   No error: ' . ($first->id === $second->id && !$second->created ? 'the second call returned the first job' : 'two jobs?') . "\n";

echo "\n5. A state that does not allow the call\n";
$client->jobs->cancel($first->id);

try {
    $client->jobs->cancel($first->id);
} catch (ConflictError $e) {
    echo "   ConflictError: {$e->getMessage()}\n";
}

echo "\n6. An API that cannot be reached, and the circuit breaker\n";
$offline = new SpooledClient(new ClientOptions(
    apiKey: apiKey(),
    baseUrl: 'http://127.0.0.1:9', // nothing listens there
    retry: RetryConfig::disabled(),
    circuitBreaker: new CircuitBreakerConfig(failureThreshold: 2),
));
for ($i = 1; $i <= 3; $i++) {
    try {
        $offline->jobs->list();
    } catch (CircuitBreakerOpenError $e) {
        echo '   CircuitBreakerOpenError: no request was sent; next try in ' . round($e->getTimeUntilRetry() ?? 0) . " s\n";
    } catch (NetworkError | TimeoutError $e) {
        echo '   ' . $e::class . ', attempt ' . $i . "\n";
    }
}

echo "\n7. All of it in one place\n";

/**
 * The order matters: the specific classes come before SpooledError.
 */
function describe(callable $call): string
{
    try {
        $call();

        return 'done';
    } catch (RateLimitError $e) {
        // A plan limit does not go away by waiting; a rate limit does.
        return $e->isQuotaExceeded()
            ? "plan limit reached: {$e->getMessage()}"
            : "slow down for {$e->getRetryAfterSeconds()} s";
    } catch (AuthenticationError) {
        return 'check the API key';
    } catch (ValidationError $e) {
        return "fix the request: {$e->getMessage()}";
    } catch (NotFoundError | ConflictError $e) {
        return "nothing to do: {$e->getMessage()}";
    } catch (SpooledError $e) {
        // Outages, and whatever is added later. The request id helps support.
        return "try later: HTTP {$e->statusCode} {$e->errorCode}, request {$e->requestId}";
    }
}

echo '   list: ' . describe(fn () => $client->jobs->list(['limit' => 1])) . "\n";
echo '   cancel again: ' . describe(fn () => $client->jobs->cancel($first->id)) . "\n";

echo "\nDone!\n";
