<?php

declare(strict_types=1);

namespace Spooled\Realtime;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use JsonException;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Spooled\Errors\NetworkError;
use Spooled\Errors\RateLimitError;
use Spooled\Errors\ServerError;
use Spooled\Errors\SpooledError;
use Spooled\Util\BaseUrl;
use Throwable;

/**
 * Server-Sent Events (SSE) client for real-time updates.
 */
final class SseClient
{
    /**
     * Seconds a single blocking read waits for bytes before the read loop gets
     * control back. It must be above zero: a zero read timeout makes the stream
     * return immediately when idle, so the loop spun at 100% CPU between events.
     * The server sends a keep-alive comment only every 15 s, so a read that times
     * out is normal and says nothing about the connection. This is also the
     * granularity at which stop() and signal handlers take effect while the
     * stream is quiet.
     */
    public const READ_TIMEOUT_SECONDS = 1.0;

    /**
     * Seconds without a single byte (events or keep-alive comments) after which
     * the connection is treated as dead and re-established. A silently dropped
     * TCP connection never reports EOF.
     */
    public const IDLE_TIMEOUT_SECONDS = 60.0;

    /**
     * A connection that lived this long (seconds) counts as healthy: only then
     * is the reconnect backoff reset. Resetting on every successful connect
     * meant a server that accepts and immediately closes was retried hot.
     */
    private const STABLE_CONNECTION_SECONDS = 30.0;

    /** Longest `Retry-After` (seconds) waited for between two connections. */
    private const MAX_SERVER_WAIT_SECONDS = 300.0;

    private readonly GuzzleClient $guzzle;

    private readonly LoggerInterface $logger;

    private readonly string $baseUrl;

    private readonly ?string $apiKey;

    private readonly ?string $accessToken;

    /**
     * Returns the caller's current JWT, or null to fall back to the API key.
     * Asked on every (re)connect so a refreshed token is picked up.
     *
     * @var callable(): ?string|null
     */
    private readonly mixed $tokenProvider;

    private bool $running = false;

    private int $reconnectDelay = 1000; // ms

    private int $maxReconnectDelay = 30000; // ms

    private int $reconnectAttempts = 0;

    private ?float $connectedAt = null;

    /** The stream has been open at least once: the address is right. */
    private bool $wasConnected = false;

    /** The bearer token of the current or last connection. */
    private ?string $presentedToken = null;

    /** The HTTP client is this class's own, not one that was passed in. */
    private readonly bool $ownHttpClient;

    /** The line that is being received. */
    private string $partialLine = '';

    /** @var array<string, callable> */
    private array $eventHandlers = [];

    /** @var array<string, callable> */
    private array $subscriptions = [];

    public function __construct(
        string $baseUrl,
        ?string $apiKey = null,
        ?string $accessToken = null,
        ?LoggerInterface $logger = null,
        ?GuzzleClient $httpClient = null,
        ?callable $tokenProvider = null,
    ) {
        $this->baseUrl = BaseUrl::root($baseUrl);
        $this->apiKey = $apiKey;
        $this->accessToken = $accessToken;
        $this->tokenProvider = $tokenProvider;
        $this->logger = $logger ?? new NullLogger();

        $this->ownHttpClient = $httpClient === null;

        // Injectable for tests and custom transports (proxies, TLS options).
        $this->guzzle = $httpClient ?? new GuzzleClient([
            'base_uri' => $this->baseUrl . '/',
            RequestOptions::STREAM => true,
            RequestOptions::READ_TIMEOUT => self::READ_TIMEOUT_SECONDS,
            RequestOptions::HEADERS => [
                'Accept' => 'text/event-stream',
                'Cache-Control' => 'no-cache',
            ],
        ]);
    }

    /**
     * Subscribe to all events.
     *
     * @param callable(array<string, mixed>): void $callback
     */
    public function subscribe(callable $callback): self
    {
        $this->subscriptions['*'] = $callback;

        return $this;
    }

    /**
     * Subscribe to events for a specific job.
     *
     * @param callable(array<string, mixed>): void $callback
     */
    public function subscribeToJob(string $jobId, callable $callback): self
    {
        $this->subscriptions["job:{$jobId}"] = $callback;

        return $this;
    }

    /**
     * Subscribe to events for a specific queue.
     *
     * @param callable(array<string, mixed>): void $callback
     */
    public function subscribeToQueue(string $queueName, callable $callback): self
    {
        $this->subscriptions["queue:{$queueName}"] = $callback;

        return $this;
    }

    /**
     * Register an event handler: an event type as the API sends it (`job.created`,
     * `job.completed`, `job.failed`, `job.status`, also accepted under its
     * WebSocket name `job.status_changed`), or `connected`, `reconnecting` and
     * `error` for the connection itself. `error` also gets the API's own error
     * events; a problem of the connection is a Throwable under `error`.
     *
     * @param callable(array<string, mixed>): void $callback
     */
    public function on(string $eventType, callable $callback): self
    {
        $this->eventHandlers[$eventType] = $callback;

        return $this;
    }

    /**
     * Start listening for events (blocking).
     *
     * Reconnects until stop() is called, also when the first attempt fails. Only
     * an answer of the API that another attempt cannot change ends it: a refused
     * credential (401), a queue outside the key's scope (403), an unknown address
     * (404), and a redirect before the first connection. That error goes to the
     * `error` handler, and is thrown when none is registered. A status that a proxy
     * sends while the API is away is an outage like any other.
     *
     * @throws SpooledError when the API refuses the stream and no `error` handler is registered
     */
    public function listen(): void
    {
        $this->running = true;

        while ($this->running) {
            $this->connectedAt = null;
            $retryAfter = null;

            try {
                $this->connect();
            } catch (Throwable $e) {
                $this->logger->error('SSE connection error', ['error' => $e->getMessage()]);
                $this->emit('error', ['error' => $e]);

                if ($e instanceof SpooledError && !$e->isTemporary($this->wasConnected) && !$this->hasAnotherToken($e)) {
                    $this->running = false;
                    if (!isset($this->eventHandlers['error'])) {
                        throw $e;
                    }
                }
                if ($e instanceof RateLimitError || $e instanceof ServerError) {
                    $retryAfter = $e->retryAfter;
                }
            }

            // Check if stop() was called while connected
            // @phpstan-ignore-next-line Running flag can be changed by stop()
            if ($this->running === false) {
                break;
            }

            // Reached after an error AND after the server closed the stream
            // cleanly (it does so every 30 minutes). Both back off: a clean
            // close used to loop straight back into connect() with no delay.
            if ($this->connectedAt !== null && microtime(true) - $this->connectedAt >= self::STABLE_CONNECTION_SECONDS) {
                $this->reconnectAttempts = 0;
            }
            $this->reconnect($retryAfter);
        }
    }

    /**
     * Whether a refused token has been replaced in the meantime.
     */
    private function hasAnotherToken(SpooledError $refusal): bool
    {
        return $refusal->statusCode === 401 && $this->currentToken() !== $this->presentedToken;
    }

    /**
     * Stop listening.
     */
    public function stop(): void
    {
        $this->running = false;
    }

    /**
     * Connect and process events.
     */
    private function connect(): void
    {
        $url = $this->buildUrl();
        $headers = $this->buildHeaders();

        $this->logger->info('Connecting to SSE endpoint', ['url' => $url]);

        // Guzzle 8 applies the read timeout to connecting and to the wait for the
        // answer too. The short one is for reading the stream, so it is set once
        // the answer is there. Guzzle 7 has no such option and needs none of this.
        $transport = null;
        $slowStart = [];
        if ($this->ownHttpClient && defined(RequestOptions::class . '::STREAM_FACTORY')) {
            $transport = new TransportCapture();
            $slowStart = [
                RequestOptions::READ_TIMEOUT => self::IDLE_TIMEOUT_SECONDS,
                // RequestOptions::STREAM_FACTORY, which Guzzle 7 does not have.
                'stream_factory' => $transport,
            ];
        }

        try {
            $response = $this->guzzle->request('GET', $url, [
                RequestOptions::HEADERS => $headers,
                RequestOptions::STREAM => true,
                RequestOptions::HTTP_ERRORS => false,
                // As in HttpClient: a redirect is an answer to report, not to follow.
                RequestOptions::ALLOW_REDIRECTS => false,
            ] + $slowStart + $this->filterQuery());
        } catch (GuzzleException $e) {
            throw new NetworkError('SSE connection failed: ' . $e->getMessage(), $e);
        }

        $transport?->setReadTimeout(self::READ_TIMEOUT_SECONDS);

        $body = $response->getBody();
        $status = $response->getStatusCode();
        if ($status >= 300 && $status < 400) {
            throw SpooledError::redirect($status, $response->getHeaderLine('Location'), $this->baseUrl . '/' . $url);
        }
        if ($status >= 400) {
            throw SpooledError::fromResponse($status, self::errorBody($body), array_map(
                static fn (array $values): string => $values[0] ?? '',
                $response->getHeaders(),
            ));
        }
        $this->connectedAt = microtime(true);
        $this->wasConnected = true;
        // The backoff is reset in listen() once the connection proves stable,
        // not here: a server that accepts and then closes straight away must
        // keep backing off.

        $this->emit('connected', []);

        $buffer = '';
        $this->partialLine = '';
        $lastByteAt = microtime(true);

        while ($this->running) {
            $received = strlen($this->partialLine);
            $line = $this->readLine($body);
            if ($line === false) {
                break; // The server closed the stream.
            }

            if ($line !== null || strlen($this->partialLine) !== $received) {
                $lastByteAt = microtime(true);
            }

            if ($line === null) {
                // The read timed out. Keep waiting, but give up on a connection
                // that has gone completely silent.
                if (microtime(true) - $lastByteAt >= self::IDLE_TIMEOUT_SECONDS) {
                    $this->logger->warning('SSE stream idle, reconnecting');

                    break;
                }

                continue;
            }

            // A blank line ends an event.
            if (rtrim($line, "\r\n") === '') {
                if ($buffer !== '') {
                    $this->processEvent($buffer);
                    $buffer = '';
                }
                continue;
            }

            $buffer .= rtrim($line, "\r\n") . "\n";
        }

        if ($buffer !== '' && $this->running) {
            $this->processEvent($buffer);
        }
    }

    /**
     * The next line, null when the read timed out first, false at the end of the
     * stream.
     *
     * Read byte by byte: on Guzzle's streaming body a fixed-size read could wait
     * until that many bytes had arrived. A read that times out makes Guzzle throw
     * "Unable to read from stream", which looked like a broken connection: every
     * quiet period of a few seconds ended the stream, and events were lost until
     * the reconnect. The stream itself is fine and can be read on.
     */
    private function readLine(StreamInterface $body): string|false|null
    {
        while (true) {
            try {
                $byte = $body->read(1);
            } catch (RuntimeException $e) {
                if ($body->getMetadata('timed_out') === true) {
                    return null;
                }

                throw new NetworkError('SSE stream broke off: ' . $e->getMessage(), $e);
            }

            if ($byte === '') {
                if ($body->eof()) {
                    return false;
                }
                // Back off a little so a stream that returns '' without
                // blocking can never turn the loop into a busy spin.
                usleep(10_000);

                return null;
            }

            $this->partialLine .= $byte;
            if ($byte === "\n") {
                $line = $this->partialLine;
                $this->partialLine = '';

                return $line;
            }
        }
    }

    /**
     * The body of a refusal, as far as it arrives at once.
     */
    private static function errorBody(StreamInterface $body): string
    {
        $text = '';

        try {
            while (strlen($text) < 65_536 && !$body->eof()) {
                $chunk = $body->read(8_192);
                if ($chunk === '') {
                    break;
                }
                $text .= $chunk;
            }
        } catch (RuntimeException) {
            // The status alone has to do.
        }

        return $text;
    }

    /**
     * Process a single SSE event.
     */
    private function processEvent(string $eventData): void
    {
        $event = $this->parseEvent($eventData);

        if ($event === null) {
            return;
        }

        $this->logger->debug('SSE event received', [
            'type' => $event['type'],
            'id' => $event['id'] ?? null,
        ]);

        // Dispatch to type-specific handlers
        $handler = $this->eventHandlers[$event['type']]
            ?? ($event['type'] === 'job.status' ? $this->eventHandlers['job.status_changed'] ?? null : null);
        if ($handler !== null) {
            try {
                $handler($event);
            } catch (Throwable $e) {
                $this->logger->warning('Event handler error', ['error' => $e->getMessage()]);
            }
        }

        // Dispatch to subscriptions
        $this->dispatchToSubscriptions($event);
    }

    /**
     * Parse SSE event data.
     *
     * @return array<string, mixed>|null
     */
    private function parseEvent(string $eventData): ?array
    {
        $lines = explode("\n", $eventData);
        $event = [
            'type' => 'message',
            'data' => '',
            'id' => null,
            'retry' => null,
        ];

        foreach ($lines as $line) {
            if ($line === '' || str_starts_with($line, ':')) {
                continue;
            }

            $colonPos = strpos($line, ':');

            if ($colonPos === false) {
                continue;
            }

            $field = substr($line, 0, $colonPos);
            $value = ltrim(substr($line, $colonPos + 1), ' ');

            switch ($field) {
                case 'event':
                    $event['type'] = $value;
                    break;
                case 'data':
                    $event['data'] .= ($event['data'] !== '' ? "\n" : '') . $value;
                    break;
                case 'id':
                    $event['id'] = $value;
                    break;
                case 'retry':
                    $event['retry'] = (int) $value;
                    if ($event['retry'] > 0) {
                        $this->reconnectDelay = $event['retry'];
                    }
                    break;
            }
        }

        if ($event['data'] === '') {
            return null;
        }
        // The key that holds the same over WebSocket, where `type` is `JobFailed`.
        $event['name'] = $event['type'];

        // Try to parse JSON data
        try {
            $parsed = json_decode($event['data'], true, 512, JSON_THROW_ON_ERROR);
            $event['data'] = $parsed;
            // The API wraps every event as {"type": "<Variant>", "data": {...}}.
            // Unwrap it so `data` holds the event fields (job_id, queue_name, ...):
            // job/queue subscriptions match on those fields and never fired
            // against the envelope. The raw envelope stays under `envelope`.
            if (
                is_array($parsed)
                && isset($parsed['type'])
                && is_string($parsed['type'])
                && array_key_exists('data', $parsed)
                && is_array($parsed['data'])
            ) {
                $event['envelope'] = $parsed;
                $event['data'] = $parsed['data'];
            }
        } catch (JsonException) {
            // Keep as string
        }

        return $event;
    }

    /**
     * Dispatch event to matching subscriptions.
     *
     * @param array<string, mixed> $event
     */
    private function dispatchToSubscriptions(array $event): void
    {
        // Global subscription
        if (isset($this->subscriptions['*'])) {
            try {
                ($this->subscriptions['*'])($event);
            } catch (Throwable $e) {
                $this->logger->warning('Subscription callback error', ['error' => $e->getMessage()]);
            }
        }

        // Check for job/queue specific subscriptions
        $data = $event['data'] ?? [];

        if (is_array($data)) {
            $jobId = $data['jobId'] ?? $data['job_id'] ?? null;
            $queueName = $data['queueName'] ?? $data['queue_name'] ?? $data['queue'] ?? null;

            if ($jobId !== null && isset($this->subscriptions["job:{$jobId}"])) {
                try {
                    ($this->subscriptions["job:{$jobId}"])($event);
                } catch (Throwable $e) {
                    $this->logger->warning('Job subscription callback error', ['error' => $e->getMessage()]);
                }
            }

            if ($queueName !== null && isset($this->subscriptions["queue:{$queueName}"])) {
                try {
                    ($this->subscriptions["queue:{$queueName}"])($event);
                } catch (Throwable $e) {
                    $this->logger->warning('Queue subscription callback error', ['error' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * Handle reconnection with backoff.
     */
    private function reconnect(?float $retryAfter = null): void
    {
        $this->reconnectAttempts++;
        $delay = (int) max(
            min($this->reconnectDelay * (2 ** ($this->reconnectAttempts - 1)), $this->maxReconnectDelay),
            min($retryAfter ?? 0.0, self::MAX_SERVER_WAIT_SECONDS) * 1000,
        );

        $this->logger->info('Reconnecting in {delay}ms', ['delay' => $delay]);
        $this->emit('reconnecting', ['delay' => $delay, 'attempt' => $this->reconnectAttempts]);

        // Sleep in slices so stop() does not have to wait out a 30 s backoff.
        $deadline = microtime(true) + $delay / 1000;
        while ($this->running && ($remaining = $deadline - microtime(true)) > 0) {
            usleep((int) min(100_000, $remaining * 1_000_000));
        }
    }

    /**
     * Build the SSE endpoint URL.
     */
    private function buildUrl(): string
    {
        // Relative, so that a path in the base URL (a proxy prefix) is kept.
        return 'api/v1/events';
    }

    /**
     * Let the server filter when there is one subscription and nothing else that
     * wants events. It also answers 403 for a queue outside the key's scope;
     * without the filter such a subscription waited forever.
     *
     * @return array{query?: array<string, string>} Guzzle options
     */
    private function filterQuery(): array
    {
        $typed = array_diff(array_keys($this->eventHandlers), ['connected', 'reconnecting', 'error']);
        if ($typed !== [] || count($this->subscriptions) !== 1) {
            return [];
        }

        [$kind, $name] = explode(':', (string) array_key_first($this->subscriptions), 2) + [1 => ''];

        return match ($kind) {
            'queue' => [RequestOptions::QUERY => ['queue' => $name]],
            'job' => [RequestOptions::QUERY => ['job_id' => $name]],
            default => [],
        };
    }

    /**
     * Build request headers.
     *
     * @return array<string, string>
     */
    private function buildHeaders(): array
    {
        $headers = [
            'Accept' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
        ];

        // Data-plane auth: the backend reads `Authorization: Bearer <token>`
        // (a JWT or a raw API key). It does NOT read X-API-Key for SSE.
        $this->presentedToken = $this->currentToken();
        if ($this->presentedToken !== null) {
            $headers['Authorization'] = 'Bearer ' . $this->presentedToken;
        }

        return $headers;
    }

    private function currentToken(): ?string
    {
        $provided = $this->tokenProvider !== null ? ($this->tokenProvider)() : null;
        foreach ([$provided, $this->accessToken, $this->apiKey] as $token) {
            if (is_string($token) && $token !== '') {
                return $token;
            }
        }

        return null;
    }

    /**
     * Emit an internal event.
     *
     * @param array<string, mixed> $data
     */
    private function emit(string $event, array $data): void
    {
        if (isset($this->eventHandlers[$event])) {
            try {
                ($this->eventHandlers[$event])($data);
            } catch (Throwable $e) {
                $this->logger->warning('Event handler error', ['event' => $event, 'error' => $e->getMessage()]);
            }
        }
    }
}
