<?php

declare(strict_types=1);

namespace Spooled\Tests\Support;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Spooled\Config\CircuitBreakerConfig;
use Spooled\Config\ClientOptions;
use Spooled\Config\RetryConfig;
use Spooled\Http\HttpClient;

/**
 * Builds a real HttpClient (real retry handler, real circuit breaker, real
 * request building) on top of a Guzzle MockHandler, so tests exercise the whole
 * client without touching the network.
 */
final class HttpClientFactory
{
    /**
     * @param array<mixed> $queue Responses and exceptions for Guzzle's MockHandler
     * @param array<string, string> $headers
     * @param array<int, array{request: \Psr\Http\Message\RequestInterface}> $history Filled with one entry per request actually sent
     */
    public static function create(
        array $queue,
        array &$history,
        ?RetryConfig $retry = null,
        ?CircuitBreakerConfig $circuitBreaker = null,
        string $apiKey = 'sp_test_key',
        string $baseUrl = 'http://api.test',
        array $headers = [],
    ): HttpClient {
        $history = [];
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        return new HttpClient(
            new ClientOptions(
                apiKey: $apiKey,
                baseUrl: $baseUrl,
                headers: $headers,
                retry: $retry ?? new RetryConfig(maxRetries: 3, baseDelay: 0.001, maxDelay: 0.01, jitter: 0.0),
                circuitBreaker: $circuitBreaker ?? new CircuitBreakerConfig(),
            ),
            handler: $stack,
        );
    }
}
