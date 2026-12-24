<?php

declare(strict_types=1);

namespace Spooled\Realtime;

use Psr\Log\LoggerInterface;
use Spooled\Config\ClientOptions;

/**
 * Unified realtime client that supports both SSE and WebSocket.
 */
final class SpooledRealtime
{
    private readonly ClientOptions $options;

    private readonly ?LoggerInterface $logger;

    private ?SseClient $sseClient = null;

    private ?WebSocketClient $wsClient = null;

    /**
     * Called on every WebSocket (re)connect. The optional bool is true after
     * close 1008, asking the provider to drop a cached JWT and mint another.
     *
     * @var callable|null
     */
    private readonly mixed $wsTokenProvider;

    /** @var callable(): ?string|null */
    private readonly mixed $accessTokenProvider;

    /**
     * @param callable|null $wsTokenProvider Returns a currently valid JWT for the
     *                                       WebSocket endpoint (which accepts no API key). Called on every
     *                                       (re)connect. When it accepts a bool, `true` means drop any cached
     *                                       JWT and log in again (close 1008).
     * @param callable(): ?string|null $accessTokenProvider Returns the caller-owned JWT for
     *                                                      SSE, or null to authenticate with the API key. Called on every (re)connect.
     */
    public function __construct(
        ClientOptions $options,
        ?LoggerInterface $logger = null,
        ?callable $wsTokenProvider = null,
        ?callable $accessTokenProvider = null,
    ) {
        $this->options = $options;
        $this->logger = $logger;
        $this->wsTokenProvider = $wsTokenProvider;
        $this->accessTokenProvider = $accessTokenProvider;
    }

    /**
     * Get SSE client (lazy initialized).
     */
    public function sse(): SseClient
    {
        if ($this->sseClient === null) {
            $this->sseClient = new SseClient(
                baseUrl: $this->options->baseUrl,
                apiKey: $this->options->apiKey,
                accessToken: $this->options->accessToken,
                logger: $this->logger,
                tokenProvider: $this->accessTokenProvider,
            );
        }

        return $this->sseClient;
    }

    /**
     * Get WebSocket client (lazy initialized).
     */
    public function ws(): WebSocketClient
    {
        if ($this->wsClient === null) {
            $this->wsClient = new WebSocketClient(
                wsUrl: $this->options->wsUrl ?? $this->deriveWsUrl($this->options->baseUrl),
                apiKey: $this->options->apiKey,
                accessToken: $this->options->accessToken,
                logger: $this->logger,
                tokenProvider: $this->wsTokenProvider,
            );
        }

        return $this->wsClient;
    }

    /**
     * Check if WebSocket support is available.
     */
    public function isWebSocketAvailable(): bool
    {
        return WebSocketClient::isAvailable();
    }

    /**
     * Create a unified subscription that uses the best available transport.
     *
     * This call BLOCKS: it opens the connection and dispatches events to the
     * callback until stop() is called (from the callback or a signal handler),
     * so code after it runs only then. Lost connections are re-established; a
     * refused credential, or a queue the API key may not see, is thrown.
     * The event is `['name' => 'job.completed', 'data' => ['job_id' => ...], ...]`
     * on both transports. Compare `name`, not `type`: over WebSocket that is still
     * `JobCompleted` (deprecated: from the next major version on `type` is the same
     * as `name`). The WebSocket also delivers the API's `ping` every 30 seconds.
     *
     * To watch several queues or jobs on one connection, chain the subscriptions
     * on sse() and then call its blocking listen() (or on ws(), then connect()).
     *
     * @param callable(array<string, mixed>): void $callback
     */
    public function subscribe(callable $callback): void
    {
        // Prefer WebSocket if available, fall back to SSE
        if ($this->isWebSocketAvailable()) {
            $this->ws()
                ->on('message', self::asStreamEvents($callback))
                ->connect();
        } else {
            $this->sse()
                ->subscribe($callback)
                ->listen();
        }
    }

    /**
     * Subscribe to job events.
     *
     * This call BLOCKS: it opens the connection and dispatches events to the
     * callback until stop() is called (from the callback or a signal handler),
     * so code after it runs only then. Lost connections are re-established; a
     * refused credential, or a queue the API key may not see, is thrown.
     * The event is `['name' => 'job.completed', 'data' => ['job_id' => ...], ...]`
     * on both transports. Compare `name`, not `type`: over WebSocket that is still
     * `JobCompleted` (deprecated: from the next major version on `type` is the same
     * as `name`). The WebSocket also delivers the API's `ping` every 30 seconds.
     *
     * To watch several queues or jobs on one connection, chain the subscriptions
     * on sse() and then call its blocking listen() (or on ws(), then connect()).
     *
     * @param callable(array<string, mixed>): void $callback
     */
    public function subscribeToJob(string $jobId, callable $callback): void
    {
        if ($this->isWebSocketAvailable()) {
            $this->ws()
                ->subscribeToJob($jobId)
                ->on('message', self::asStreamEvents($callback, 'job_id', $jobId))
                ->connect();
        } else {
            $this->sse()
                ->subscribeToJob($jobId, $callback)
                ->listen();
        }
    }

    /**
     * Subscribe to queue events.
     *
     * This call BLOCKS: it opens the connection and dispatches events to the
     * callback until stop() is called (from the callback or a signal handler),
     * so code after it runs only then. Lost connections are re-established; a
     * refused credential, or a queue the API key may not see, is thrown.
     * The event is `['name' => 'job.completed', 'data' => ['job_id' => ...], ...]`
     * on both transports. Compare `name`, not `type`: over WebSocket that is still
     * `JobCompleted` (deprecated: from the next major version on `type` is the same
     * as `name`). The WebSocket also delivers the API's `ping` every 30 seconds.
     *
     * To watch several queues or jobs on one connection, chain the subscriptions
     * on sse() and then call its blocking listen() (or on ws(), then connect()).
     *
     * @param callable(array<string, mixed>): void $callback
     */
    public function subscribeToQueue(string $queueName, callable $callback): void
    {
        if ($this->isWebSocketAvailable()) {
            $this->ws()
                ->subscribeToQueue($queueName)
                ->on('message', self::asStreamEvents($callback, 'queue_name', $queueName))
                ->connect();
        } else {
            $this->sse()
                ->subscribeToQueue($queueName, $callback)
                ->listen();
        }
    }

    /**
     * Give a callback the events of the WebSocket in the shape of the SSE stream,
     * and for one queue or job only its events. A ping belongs to none and always
     * arrives, as before: a program may use it as its clock.
     *
     * @param callable(array<string, mixed>): void $callback
     * @return callable(array<string, mixed>): void
     */
    private static function asStreamEvents(callable $callback, ?string $field = null, ?string $value = null): callable
    {
        return static function (array $message) use ($callback, $field, $value): void {
            $event = WebSocketClient::toStreamEvent($message);
            if ($field !== null
                && !in_array($event['name'], ['ping', 'error'], true)
                && ($event['data'][$field] ?? null) !== $value) {
                return;
            }

            $callback($event);
        };
    }

    /**
     * Stop all realtime connections. Safe to call from an event callback or a
     * signal handler: a blocking subscribe call returns once the current
     * event has been handled.
     */
    public function stop(): void
    {
        $this->sseClient?->stop();
        $this->wsClient?->disconnect();
    }

    /**
     * Derive WebSocket URL from HTTP URL.
     */
    private function deriveWsUrl(string $httpUrl): string
    {
        return preg_replace('/^http/', 'ws', $httpUrl) ?? $httpUrl;
    }
}
