<?php

declare(strict_types=1);

namespace Spooled\Realtime;

use Closure;
use GuzzleHttp\Psr7\Message;
use JsonException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionFunction;
use RuntimeException;
use Spooled\Errors\SpooledError;
use Spooled\Util\BaseUrl;
use Throwable;

/**
 * WebSocket client for real-time updates.
 *
 * Note: Requires ratchet/pawl for WebSocket support.
 * Install with: composer require ratchet/pawl
 */
final class WebSocketClient
{
    /**
     * Maps the backend's PascalCase event `type` (the RealtimeEvent enum
     * variant name serialized by the server) to the SDK's dotted event names
     * used when registering typed handlers via on(). See the backend
     * RealtimeEvent enum in src/api/handlers/realtime.rs for the full set.
     *
     * @var array<string, string>
     */
    private const EVENT_TYPE_MAP = [
        'JobStatusChange' => 'job.status_changed',
        'JobCreated' => 'job.created',
        'JobCompleted' => 'job.completed',
        'JobFailed' => 'job.failed',
        'QueueStats' => 'queue.stats',
        'WorkerHeartbeat' => 'worker.heartbeat',
        'WorkerRegistered' => 'worker.registered',
        'WorkerDeregistered' => 'worker.deregistered',
        'SystemHealth' => 'system.health',
        'Ping' => 'ping',
        'Error' => 'error',
    ];

    /**
     * A connection that lived this long (seconds) counts as healthy: only then
     * is the reconnect backoff reset. Resetting on every successful open meant
     * a server that accepts and immediately closes was retried hot.
     */
    private const STABLE_CONNECTION_SECONDS = 30.0;

    /**
     * The API sends a ping event every 30 s. Without any message for this long
     * (seconds) the connection is dead: a TCP connection that was cut silently
     * never reports a close.
     */
    private const IDLE_TIMEOUT_SECONDS = 90.0;

    private const LIVENESS_CHECK_SECONDS = 10.0;

    /**
     * How long an attempt to connect may take (seconds). The connector limits
     * the way to the server, but not the wait for its answer to the handshake.
     */
    private const HANDSHAKE_TIMEOUT_SECONDS = 30.0;

    /**
     * WebSocket close code 1008 (policy violation). The server uses it when the
     * access token expired or authorization was revoked, and it means that
     * token must not be presented again.
     */
    private const CLOSE_DO_NOT_REUSE_TOKEN = 1008;

    private const TOKEN_REFUSED = 'WebSocket closed with 1008 or refused with HTTP 401 (token expired or authorization '
        . 'revoked). The rejected access token will not be reused.';

    private readonly LoggerInterface $logger;

    private readonly string $wsUrl;

    private readonly ?string $apiKey;

    private readonly ?string $accessToken;

    /**
     * Returns a currently valid JWT, or null. Asked again on every (re)connect so
     * a long-lived connection loop never presents an expired token; the caller
     * decides how the token is minted and cached.
     *
     * Close 1008 calls it with `true` when the callable accepts an argument.
     * That asks the caller to drop a cached JWT and log in with the API key:
     * a session can be revoked while the cached token is still inside its
     * lifetime, and treating the repeated string as terminal would end
     * auto-reconnect until the cache expired. The fresh token is presented
     * once. A provider that hands back a token the server already rejected, or
     * a second close 1008 for that fresh token before the socket has stayed
     * up, stops the loop. Zero-argument providers are called with no argument.
     *
     * @var callable|null
     */
    private readonly mixed $tokenProvider;

    private bool $running = false;

    private mixed $connection = null;

    /** The promise of the connector while a connection is being opened. */
    private mixed $attempt = null;

    private int $reconnectDelay = 1000;

    private int $maxReconnectDelay = 30000;

    private int $reconnectAttempts = 0;

    /** When the current socket opened. Null while disconnected. */
    private ?float $connectedAt = null;

    /** A socket has been open at least once: the address is right. */
    private bool $wasConnected = false;

    /**
     * The access token actually placed on the last connection URL. Close 1008
     * rejects this value, not whichever token happens to be configured now.
     */
    private ?string $presentedToken = null;

    /**
     * Tokens the server rejected with close 1008. Each is presented at most
     * once; a forced refresh may supply a replacement, which is itself
     * presented once.
     *
     * @var array<string, true>
     */
    private array $rejectedTokens = [];

    /**
     * Set by close 1008 so the next resolve asks the provider to mint a new
     * JWT instead of returning its cached one.
     */
    private bool $forceTokenRefresh = false;

    /**
     * The token presented after that forced refresh. A close 1008 for this
     * same value, before the socket has stayed up, means the fresh token was
     * rejected too. Cleared once a connection proves stable, so a later
     * revocation can refresh again.
     */
    private ?string $refreshedToken = null;

    /** @var array<string, callable> */
    private array $eventHandlers = [];

    /** @var list<array{queue: ?string, jobId: ?string}> */
    private array $subscriptions = [];

    /** A subscription for a queue or a job was made: from then on only matching events count. */
    private bool $filtered = false;

    /** Goes up with every connect() and disconnect() and with an unanswered attempt; what belongs to an older one is dropped. */
    private int $generation = 0;

    /** When the last message arrived on the current socket. */
    private float $lastMessageAt = 0.0;

    /** @var array<string, \React\EventLoop\TimerInterface> */
    private array $timers = [];

    /** Why the client stopped by itself. */
    private ?Throwable $stopError = null;

    public function __construct(
        string $wsUrl,
        ?string $apiKey = null,
        ?string $accessToken = null,
        ?LoggerInterface $logger = null,
        ?callable $tokenProvider = null,
    ) {
        $this->wsUrl = BaseUrl::root($wsUrl);
        $this->apiKey = $apiKey;
        $this->accessToken = $accessToken;
        $this->logger = $logger ?? new NullLogger();
        $this->tokenProvider = $tokenProvider;
    }

    /**
     * Check if WebSocket support is available.
     */
    public static function isAvailable(): bool
    {
        return class_exists(\Ratchet\Client\WebSocket::class);
    }

    /**
     * Subscribe to updates for a queue and/or a specific job.
     *
     * Sends the backend's subscribe command ({cmd: 'subscribe', queue, job_id}).
     * The server does not send a subscribe acknowledgement, so this does not
     * block waiting for one. Several subscriptions add up. Without any, every
     * event of the organization is delivered.
     */
    public function subscribe(?string $queue = null, ?string $jobId = null): self
    {
        $this->subscriptions[] = ['queue' => $queue, 'jobId' => $jobId];
        $this->filtered = $this->filtered || $queue !== null || $jobId !== null;

        if ($this->connection !== null) {
            $this->sendSubscribe($queue, $jobId);
        }

        return $this;
    }

    /**
     * Unsubscribe from updates for a queue and/or a specific job.
     *
     * As on the server, a queue also ends the subscriptions for single jobs in
     * it. Once a subscription was made, removing the last one means no events,
     * not all of them.
     */
    public function unsubscribe(?string $queue = null, ?string $jobId = null): self
    {
        $this->subscriptions = array_values(array_filter(
            $this->subscriptions,
            static fn (array $sub): bool => $queue === null && $jobId === null
                ? $sub['queue'] !== null || $sub['jobId'] !== null
                : !(($queue === null || $sub['queue'] === $queue) && ($jobId === null || $sub['jobId'] === $jobId)),
        ));

        if ($this->connection !== null) {
            $this->sendUnsubscribe($queue, $jobId);
        }

        return $this;
    }

    /**
     * Subscribe to job events.
     */
    public function subscribeToJob(string $jobId): self
    {
        return $this->subscribe(jobId: $jobId);
    }

    /**
     * Subscribe to queue events.
     */
    public function subscribeToQueue(string $queueName): self
    {
        return $this->subscribe(queue: $queueName);
    }

    /**
     * Register an event handler.
     *
     * @param callable(array<string, mixed>): void $callback
     */
    public function on(string $event, callable $callback): self
    {
        $this->eventHandlers[$event] = $callback;

        return $this;
    }

    /**
     * Connect to the WebSocket server (blocking).
     *
     * Reconnects until disconnect() is called, also when the first attempt
     * fails. Only a refusal by the API that another attempt cannot change ends
     * it: a rejected token that cannot be replaced, a queue outside the key's
     * scope, an unknown address, and a redirect before the first connection. That
     * error goes to the `error` handler, and is thrown when none is registered. A
     * status that a proxy sends while the API is away is an outage like any other.
     */
    public function connect(): void
    {
        if (!self::isAvailable()) {
            throw new RuntimeException(
                'WebSocket support requires ratchet/pawl. Install with: composer require ratchet/pawl',
            );
        }

        // The /api/v1/ws endpoint only authenticates a JWT in ?token=. A raw
        // API key is not accepted there; it must first be exchanged for an
        // access token via POST /api/v1/auth/login.
        try {
            $token = $this->resolveAccessToken();
        } catch (SpooledError $e) {
            if (!$e->isTemporary($this->wasConnected)) {
                throw $e;
            }
            // The API is down just now: openConnection() asks again and backs off.
            $token = '';
        }

        if ($token === null) {
            if ($this->rejectedTokens !== []) {
                throw new RuntimeException(
                    'WebSocket authorization failed (close 1008). The rejected access token will not be reused.',
                );
            }

            $hint = ($this->apiKey !== null && $this->apiKey !== '')
                ? ' An API key was provided, but the WebSocket endpoint only accepts a JWT;'
                    . ' exchange it for an access token via POST /api/v1/auth/login first.'
                : '';

            throw new RuntimeException(
                'WebSocket authentication requires a JWT access token (?token=).' . $hint,
            );
        }

        // Whatever is left of an earlier connect() ends here.
        $this->dropConnection();
        $this->running = true;
        $this->stopError = null;

        // Establish the connection, then run the event loop exactly once.
        // Reconnection re-establishes the connection on the already-running
        // loop (see scheduleReconnect) and must NOT call run() again.
        $this->openConnection();

        \React\EventLoop\Loop::get()->run();

        // @phpstan-ignore-next-line Set by stopWith() while the loop ran
        if ($this->stopError !== null && !isset($this->eventHandlers['error'])) {
            throw $this->stopError;
        }
    }

    /**
     * End the current connection attempt, socket and timers, without events.
     */
    private function dropConnection(): void
    {
        $this->generation++;
        foreach ($this->timers as $timer) {
            \React\EventLoop\Loop::get()->cancelTimer($timer);
        }
        $this->timers = [];
        $this->connectedAt = null;

        $attempt = $this->attempt;
        $this->attempt = null;
        $attempt?->cancel();

        $connection = $this->connection;
        $this->connection = null;
        if ($connection !== null) {
            $connection->close();
        }
    }

    /**
     * Stop reconnecting for a reason that another attempt cannot change.
     */
    private function stopWith(Throwable $reason): void
    {
        $this->running = false;
        $this->stopError = $reason;
        $this->logger->error($reason->getMessage());
        $this->emit('error', ['error' => $reason]);
    }

    /**
     * Open a WebSocket connection on the shared React event loop without
     * running the loop. Safe to call from a reconnect timer.
     */
    private function openConnection(): void
    {
        try {
            $url = $this->buildUrl();
        } catch (Throwable $e) {
            // Minting a fresh token failed (network, rate limit): retry later
            // rather than letting the exception unwind the running event loop.
            // A refused API key does not come back by itself.
            if ($e instanceof SpooledError && !$e->isTemporary($this->wasConnected)) {
                $this->stopWith($e);

                return;
            }

            $this->logger->error('WebSocket token unavailable', ['error' => $e->getMessage()]);
            $this->emit('error', ['error' => $e]);

            if ($this->running) {
                $this->scheduleReconnect();
            }

            return;
        }

        // No token to dial. After close 1008 this means the forced refresh
        // handed back a token the server already rejected (or there was no
        // provider to mint one). Stop instead of reconnecting with nothing.
        if ($this->presentedToken === null) {
            $this->stopWith(new RuntimeException(
                $this->rejectedTokens !== []
                    ? self::TOKEN_REFUSED
                    : 'WebSocket authentication requires a JWT access token (?token=).',
            ));

            return;
        }

        $this->logger->info('Connecting to WebSocket');

        // Use the shared React event loop and Ratchet client
        $loop = \React\EventLoop\Loop::get();
        $connector = new \Ratchet\Client\Connector($loop);

        $generation = $this->generation;

        $this->timers['handshake'] = $loop->addTimer(self::HANDSHAKE_TIMEOUT_SECONDS, function (): void {
            // Dropped first: the connector's own error for it names the address with the token.
            $this->dropConnection();
            $this->connectionRefused(new RuntimeException(
                'No answer to the WebSocket handshake for ' . (int) self::HANDSHAKE_TIMEOUT_SECONDS . ' seconds',
            ));
        });
        $this->attempt = $connector($url);
        $this->attempt->then(
            function (\Ratchet\Client\WebSocket $conn) use ($generation): void {
                if ($generation !== $this->generation) {
                    // disconnect() was called while this was being opened.
                    $conn->close();

                    return;
                }

                $this->attemptEnded();
                $this->connection = $conn;
                $this->noteConnected();
                $this->emit('connected', []);
                if ($this->connection !== $conn) {
                    return; // The handler called disconnect().
                }

                // Replay pending subscriptions on (re)connect.
                foreach ($this->subscriptions as $sub) {
                    $this->sendSubscribe($sub['queue'], $sub['jobId']);
                }

                $conn->on('message', function (\Ratchet\RFC6455\Messaging\MessageInterface $msg) use ($conn): void {
                    if ($this->connection === $conn) {
                        $this->handleMessage((string) $msg);
                    }
                });
                $conn->on('ping', function (): void {
                    $this->lastMessageAt = microtime(true);
                });
                $this->timers['liveness'] = \React\EventLoop\Loop::get()->addPeriodicTimer(
                    self::LIVENESS_CHECK_SECONDS,
                    fn () => $this->checkLiveness(),
                );

                // Explicitly nullable: an implicit nullable via `= null` is
                // deprecated in PHP 8.4 and would become an error later.
                $conn->on('close', function (?int $code = null, ?string $reason = null) use ($conn): void {
                    if ($this->connection === $conn) {
                        $this->connectionEnded($code, $reason);
                    }
                });
            },
            function (Throwable $e) use ($generation): void {
                if ($generation === $this->generation) {
                    $this->attemptEnded();
                    $this->connectionRefused($e);
                }
            },
        );
    }

    private function attemptEnded(): void
    {
        $this->attempt = null;
        $this->cancelTimer('handshake');
    }

    /**
     * The open socket ended without disconnect().
     */
    private function connectionEnded(?int $code, ?string $reason): void
    {
        $this->connection = null;
        $this->cancelTimer('liveness');
        $this->emit('disconnected', ['code' => $code, 'reason' => $reason]);

        if ($this->running) {
            $this->scheduleReconnect($code);
        }
    }

    /**
     * The socket never opened. The connector reports an HTTP answer other than
     * 101 as an exception with the answer as its message.
     */
    private function connectionRefused(Throwable $e): void
    {
        $refusal = $this->refusal($e->getMessage());
        // A 401 of the API says the same as close 1008: this token is no longer good.
        $tokenRefused = $refusal !== null && $refusal->statusCode === 401 && !$refusal->isForeignAnswer();
        if ($refusal !== null && !$tokenRefused && !$refusal->isTemporary($this->wasConnected)) {
            $this->stopWith(new RuntimeException(
                "The API refused the WebSocket (HTTP {$refusal->statusCode}): {$refusal->getMessage()}",
                $refusal->statusCode,
                $e,
            ));

            return;
        }

        $this->logger->error('WebSocket connection failed', ['error' => $e->getMessage()]);
        $this->emit('error', ['error' => $e]);

        if ($this->running) {
            $this->scheduleReconnect($tokenRefused ? self::CLOSE_DO_NOT_REUSE_TOKEN : null);
        }
    }

    /**
     * The HTTP answer in the connector's message. Its body may be missing: the
     * connector reports the answer as soon as it has the headers.
     */
    private function refusal(string $answer): ?SpooledError
    {
        try {
            $response = Message::parseResponse($answer);
        } catch (Throwable) {
            return null; // No HTTP answer: not connected, timed out.
        }

        $status = $response->getStatusCode();
        if ($status >= 300 && $status < 400) {
            return SpooledError::redirect(
                $status,
                $response->getHeaderLine('Location'),
                (string) preg_replace('/^ws/', 'http', $this->wsUrl) . '/api/v1/ws',
            );
        }

        return $status >= 400
            ? SpooledError::fromResponse($status, (string) $response->getBody(), $response->getHeaders())
            : null;
    }

    /**
     * Replace a connection that has gone completely silent.
     */
    private function checkLiveness(): void
    {
        $connection = $this->connection;
        if ($connection === null || microtime(true) - $this->lastMessageAt < self::IDLE_TIMEOUT_SECONDS) {
            return;
        }

        $this->logger->warning('WebSocket idle, reconnecting');
        $this->connectionEnded(null, 'No message for ' . (int) self::IDLE_TIMEOUT_SECONDS . ' seconds');
        $connection->close();
    }

    private function cancelTimer(string $name): void
    {
        if (isset($this->timers[$name])) {
            \React\EventLoop\Loop::get()->cancelTimer($this->timers[$name]);
            unset($this->timers[$name]);
        }
    }

    /**
     * Disconnect from the WebSocket server. A connection that is just being
     * opened and a reconnect that is planned are dropped too, and a blocking
     * connect() returns.
     */
    public function disconnect(): void
    {
        // running is cleared before close, so the close handler never reaches
        // noteDisconnect. A socket that stayed up would otherwise keep its
        // spent reconnect count, and the next connect() would die after one
        // more drop. Refill it here, while connectedAt is still known.
        if ($this->connectionWasStable()) {
            $this->reconnectAttempts = 0;
            $this->refreshedToken = null;
        }
        $this->running = false;

        $connection = $this->connection;
        $this->dropConnection();
        if ($connection !== null) {
            $this->emit('disconnected', ['code' => 1000, 'reason' => '']);
        }
    }

    /**
     * Send a message.
     *
     * @param array<string, mixed> $data
     */
    public function send(array $data): void
    {
        if ($this->connection === null) {
            throw new RuntimeException('Not connected');
        }

        $this->connection->send(json_encode($data));
    }

    /**
     * Handle incoming message.
     */
    private function handleMessage(string $message): void
    {
        try {
            $data = json_decode($message, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->logger->warning('Invalid JSON message', ['error' => $e->getMessage()]);

            return;
        }

        $this->lastMessageAt = microtime(true);
        if (!is_array($data) || !$this->isWanted($data)) {
            return;
        }

        // The backend serializes each event with its PascalCase enum variant
        // as `type` (e.g. "JobCompleted"). Map it to the SDK's dotted event
        // name (e.g. "job.completed") so typed handlers registered via on()
        // actually fire. Unknown types pass through unchanged.
        $rawType = $data['type'] ?? 'message';
        $type = self::EVENT_TYPE_MAP[$rawType] ?? $rawType;
        $this->logger->debug('WebSocket message received', ['type' => $type, 'rawType' => $rawType]);

        // Dispatch to type-specific handlers. The SSE stream calls a status change
        // `job.status`; a handler for that name works here too.
        $handler = $this->eventHandlers[$type]
            ?? ($type === 'job.status_changed' ? $this->eventHandlers['job.status'] ?? null : null);
        if ($handler !== null) {
            try {
                $handler($data);
            } catch (Throwable $e) {
                $this->logger->warning('Event handler error', ['error' => $e->getMessage()]);
            }
        }

        // Dispatch to generic message handler
        if (isset($this->eventHandlers['message'])) {
            try {
                ($this->eventHandlers['message'])($data);
            } catch (Throwable $e) {
                $this->logger->warning('Message handler error', ['error' => $e->getMessage()]);
            }
        }

        // Nothing is read while a handler works, so that time is no silence of the server.
        $this->lastMessageAt = microtime(true);
    }

    /**
     * Whether an event matches the subscriptions. The server filters too, but it
     * sends everything between opening the socket and the first subscribe
     * command, and again once the last filter is gone.
     *
     * @param array<string, mixed> $message
     */
    private function isWanted(array $message): bool
    {
        if (!$this->filtered || in_array($message['type'] ?? null, ['Ping', 'Error'], true)) {
            return true;
        }

        $event = is_array($message['data'] ?? null) ? $message['data'] : [];
        foreach ($this->subscriptions as $sub) {
            if (($sub['queue'] === null || $sub['queue'] === ($event['queue_name'] ?? null))
                && ($sub['jobId'] === null || $sub['jobId'] === ($event['job_id'] ?? null))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The event in the shape of the SSE stream: `name` as the API names it there,
     * `data` with the event's fields, the raw message under `envelope`. `type` stays
     * the one of the raw message (`JobFailed`), which programs compare with.
     *
     * @internal
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    public static function toStreamEvent(array $message): array
    {
        $rawType = is_string($message['type'] ?? null) ? $message['type'] : 'message';
        $name = self::EVENT_TYPE_MAP[$rawType] ?? $rawType;

        return [
            'type' => $rawType,
            'name' => $name === 'job.status_changed' ? 'job.status' : $name,
            'data' => $message['data'] ?? [],
            'id' => null,
            'retry' => null,
            'envelope' => $message,
        ];
    }

    /**
     * Send subscribe command in the backend's ClientCommand shape.
     */
    private function sendSubscribe(?string $queue, ?string $jobId): void
    {
        $this->send([
            'cmd' => 'subscribe',
            'queue' => $queue,
            'job_id' => $jobId,
        ]);
    }

    /**
     * Send unsubscribe command in the backend's ClientCommand shape.
     */
    private function sendUnsubscribe(?string $queue, ?string $jobId): void
    {
        $this->send([
            'cmd' => 'unsubscribe',
            'queue' => $queue,
            'job_id' => $jobId,
        ]);
    }

    /**
     * The socket opened. The attempt counter stays as it is: clearing it here
     * made a server that accepts and then closes straight away reconnect
     * forever. {@see noteDisconnect()} resets it only after the socket has
     * stayed up.
     */
    private function noteConnected(): void
    {
        $this->connectedAt = microtime(true);
        $this->wasConnected = true;
        $this->lastMessageAt = $this->connectedAt;
    }

    /**
     * Account for one dropped or refused connection.
     *
     * @return string|null Why reconnecting must stop, or null to schedule another attempt
     */
    private function noteDisconnect(?int $closeCode): ?string
    {
        // A socket that stayed up earned a fresh attempt budget, and the token
        // that kept it up is no longer "the fresh token from the last 1008".
        // A revocation after that is a new event and may refresh again.
        $stable = $this->connectionWasStable();
        if ($stable) {
            $this->reconnectAttempts = 0;
            $this->refreshedToken = null;
        }
        $this->connectedAt = null;

        // 1008: this token is done (expired or revoked). Ask the provider to
        // drop its cache and log in again, then present that fresh token once.
        // Stop when there is no provider, or when the token we just minted is
        // rejected before the socket has stayed up.
        if ($closeCode === self::CLOSE_DO_NOT_REUSE_TOKEN) {
            if ($this->presentedToken !== null && $this->presentedToken !== '') {
                $this->rejectedTokens[$this->presentedToken] = true;
            }

            $freshTokenRejected = !$stable
                && $this->presentedToken !== null
                && $this->presentedToken === $this->refreshedToken;
            if ($freshTokenRejected || $this->tokenProvider === null) {
                $this->forceTokenRefresh = false;

                return self::TOKEN_REFUSED;
            }

            $this->forceTokenRefresh = true;
        }

        // Every attempt grows the backoff delay, up to its maximum. There is no
        // last attempt: a server that accepts and closes (its event channel is
        // down) comes back like one that cannot be reached.
        $this->reconnectAttempts++;

        return null;
    }

    /**
     * Schedule a reconnection attempt.
     */
    private function scheduleReconnect(?int $closeCode = null): void
    {
        $stopReason = $this->noteDisconnect($closeCode);
        if ($stopReason !== null) {
            $this->stopWith(new RuntimeException($stopReason));

            return;
        }

        $delay = (int) min(
            $this->reconnectDelay * (2 ** ($this->reconnectAttempts - 1)),
            $this->maxReconnectDelay,
        );

        $this->logger->info('Reconnecting in {delay}ms', ['delay' => $delay]);
        $generation = $this->generation;
        $this->emit('reconnecting', ['delay' => $delay, 'attempt' => $this->reconnectAttempts]);
        if ($generation !== $this->generation) {
            return; // The handler called disconnect().
        }

        $this->timers['reconnect'] = \React\EventLoop\Loop::get()->addTimer($delay / 1000, function (): void {
            unset($this->timers['reconnect']);
            if ($this->running) {
                // Re-establish on the already-running loop. Do NOT call
                // connect() here: that would invoke Loop::run() a second time
                // while the outer run() is still on the stack.
                $this->openConnection();
            }
        });
    }

    /**
     * Build the WebSocket URL with authentication.
     */
    private function buildUrl(): string
    {
        $token = $this->resolveAccessToken();
        // Remember which token this URL carries so a later close 1008 rejects
        // that value, even if the provider has moved on by then.
        $this->presentedToken = $token;

        $url = $this->wsUrl . '/api/v1/ws';

        // The backend /ws endpoint authenticates only a JWT in ?token=.
        // connect() guarantees an access token is present; there is no
        // api_key fallback because the endpoint does not accept it.
        if ($token !== null) {
            $query = ['token' => $token];
            // A single filter goes along: the server then sends nothing else from
            // the start, and answers 403 for a queue outside the key's scope. It
            // ignores a later subscribe command for such a queue.
            if (count($this->subscriptions) === 1) {
                $query += array_filter([
                    'queue' => $this->subscriptions[0]['queue'],
                    'job_id' => $this->subscriptions[0]['jobId'],
                ], static fn (?string $value): bool => $value !== null);
            }
            $url .= '?' . http_build_query($query);
        }

        return $url;
    }

    /**
     * The socket has been open long enough to count as healthy.
     */
    private function connectionWasStable(): bool
    {
        return $this->connectedAt !== null
            && (microtime(true) - $this->connectedAt) >= self::STABLE_CONNECTION_SECONDS;
    }

    /**
     * The JWT to present right now: the provider's (fresh each call) when one
     * is configured, else the static access token. A token the server rejected
     * with close 1008 is skipped. After that close the provider is asked to
     * mint a replacement first, so a cached copy of the rejected JWT is not
     * treated as terminal until the replacement has been rejected too.
     */
    private function resolveAccessToken(): ?string
    {
        if ($this->tokenProvider !== null) {
            $forceRefresh = $this->forceTokenRefresh;
            $token = $this->callTokenProvider($forceRefresh);
            if (is_string($token) && $token !== '') {
                if ($forceRefresh) {
                    $this->forceTokenRefresh = false;
                    if (isset($this->rejectedTokens[$token])) {
                        // Asked for a new JWT and got one the server already
                        // rejected. There is nothing new to dial.
                        $this->refreshedToken = $token;

                        return null;
                    }
                    $this->refreshedToken = $token;
                } elseif (isset($this->rejectedTokens[$token])) {
                    return null;
                }

                return $token;
            }
        }

        if (
            $this->accessToken !== null
            && $this->accessToken !== ''
            && !isset($this->rejectedTokens[$this->accessToken])
        ) {
            return $this->accessToken;
        }

        return null;
    }

    /**
     * Call the token provider. `true` is passed only when a refresh was
     * requested and the callable accepts an argument, so existing
     * zero-argument providers keep their old signature.
     */
    private function callTokenProvider(bool $forceRefresh): mixed
    {
        $provider = $this->tokenProvider;
        if (!is_callable($provider)) {
            return null;
        }

        $function = new ReflectionFunction(Closure::fromCallable($provider));
        if ($forceRefresh && $function->getNumberOfParameters() >= 1) {
            return $function->invoke(true);
        }

        return $function->invoke();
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
