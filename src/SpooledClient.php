<?php

declare(strict_types=1);

namespace Spooled;

use JsonException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Spooled\Config\ClientOptions;
use Spooled\Grpc\GrpcOptions;
use Spooled\Grpc\SpooledGrpcClient;
use Spooled\Http\HttpClient;
use Spooled\Realtime\SpooledRealtime;
use Spooled\Resources\AdminResource;
use Spooled\Resources\ApiKeysResource;
use Spooled\Resources\AuthResource;
use Spooled\Resources\BillingResource;
use Spooled\Resources\DashboardResource;
use Spooled\Resources\HealthResource;
use Spooled\Resources\JobsResource;
use Spooled\Resources\MetricsResource;
use Spooled\Resources\OrganizationsResource;
use Spooled\Resources\QueuesResource;
use Spooled\Resources\SchedulesResource;
use Spooled\Resources\WebhookIngestionResource;
use Spooled\Resources\WebhooksResource;
use Spooled\Resources\WorkersResource;
use Spooled\Resources\WorkflowsResource;
use Spooled\Types\RateLimitInfo;

/**
 * Spooled Cloud SDK client.
 *
 * Main entry point for interacting with the Spooled Cloud API.
 *
 * @example
 * ```php
 * $client = new SpooledClient(new ClientOptions(
 *     apiKey: 'sk_test_...',
 *     baseUrl: 'https://api.spooled.cloud',
 * ));
 *
 * // Create a job
 * $job = $client->jobs->create([
 *     'queue' => 'my-queue',
 *     'payload' => ['data' => 'value'],
 * ]);
 * ```
 */
final class SpooledClient
{
    /**
     * Refresh the realtime JWT this many seconds before it actually expires, so
     * a token is never used right at the edge of its validity window.
     */
    private const TOKEN_EXPIRY_LEEWAY_SECONDS = 60;

    private const MIN_GRPC_TIMEOUT_SECONDS = 5.0;

    /** How long a server on localhost may take to answer a TLS handshake. */
    private const LOCAL_PROBE_SECONDS = 1.0;

    /** Jobs resource */
    public readonly JobsResource $jobs;

    /** Queues resource */
    public readonly QueuesResource $queues;

    /** Workers resource */
    public readonly WorkersResource $workers;

    /** Schedules resource */
    public readonly SchedulesResource $schedules;

    /** Workflows resource */
    public readonly WorkflowsResource $workflows;

    /** Webhooks resource */
    public readonly WebhooksResource $webhooks;

    /** API keys resource */
    public readonly ApiKeysResource $apiKeys;

    /** Organizations resource */
    public readonly OrganizationsResource $organizations;

    /** Admin resource */
    public readonly AdminResource $admin;

    /** Auth resource */
    public readonly AuthResource $auth;

    /** Dashboard resource */
    public readonly DashboardResource $dashboard;

    /** Health resource */
    public readonly HealthResource $health;

    /** Metrics resource */
    public readonly MetricsResource $metrics;

    /** Webhook ingestion resource */
    public readonly WebhookIngestionResource $ingest;

    /** Billing resource */
    public readonly BillingResource $billing;

    private readonly HttpClient $httpClient;

    /** The options the client was built with, and the tokens set since. */
    private ClientOptions $options;

    private readonly LoggerInterface $logger;

    private ?SpooledGrpcClient $grpcClient = null;

    private ?GrpcOptions $grpcOptions = null;

    private ?SpooledRealtime $realtimeClient = null;

    /**
     * Cached JWT obtained by exchanging the API key for realtime auth.
     *
     * Reused across realtime() calls and reconnects until it nears expiry so a
     * reconnect storm does not hammer POST /api/v1/auth/login (rate limited, 429).
     */
    private ?string $cachedRealtimeToken = null;

    /**
     * Unix timestamp (seconds) at which the cached realtime JWT expires, or null
     * when it could not be determined.
     */
    private ?int $cachedRealtimeTokenExpiresAt = null;

    public function __construct(ClientOptions $options)
    {
        $this->options = $options;
        $this->logger = $options->logger ?? new NullLogger();
        $this->httpClient = new HttpClient($options, $this->logger);

        // Initialize resources
        $this->jobs = new JobsResource($this->httpClient);
        $this->queues = new QueuesResource($this->httpClient);
        $this->workers = new WorkersResource($this->httpClient);
        $this->schedules = new SchedulesResource($this->httpClient);
        $this->workflows = new WorkflowsResource($this->httpClient);
        $this->webhooks = new WebhooksResource($this->httpClient);
        $this->apiKeys = new ApiKeysResource($this->httpClient);
        $this->organizations = new OrganizationsResource($this->httpClient);
        $this->admin = new AdminResource($this->httpClient, $options->adminKey);
        $this->auth = new AuthResource($this->httpClient);
        $this->dashboard = new DashboardResource($this->httpClient);
        $this->health = new HealthResource($this->httpClient);
        $this->metrics = new MetricsResource($this->httpClient);
        $this->ingest = new WebhookIngestionResource($this->httpClient);
        $this->billing = new BillingResource($this->httpClient);
    }

    /**
     * Get the underlying HTTP client.
     */
    public function getHttpClient(): HttpClient
    {
        return $this->httpClient;
    }

    /**
     * Get the client options/config, with the tokens set since.
     */
    public function getOptions(): ClientOptions
    {
        return $this->options;
    }

    /**
     * Get the client configuration (alias for getOptions).
     *
     * This matches the Node.js SDK's getConfig() method.
     */
    public function getConfig(): ClientOptions
    {
        return $this->options;
    }

    /**
     * Get the logger instance.
     */
    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Update the access token (for token refresh flows).
     */
    public function setAccessToken(string $token): void
    {
        $this->httpClient->setAccessToken($token);
        // A worker's lease renewal and realtime() build their own connections
        // from the options; they went on with the token that had expired.
        $this->options = $this->options->with(['accessToken' => $token]);
    }

    /**
     * Update the refresh token.
     */
    public function setRefreshToken(string $token): void
    {
        $this->httpClient->setRefreshToken($token);
        $this->options = $this->options->with(['refreshToken' => $token]);
    }

    /**
     * Rate-limit budget from the most recent response that carried the
     * `X-RateLimit-*` headers: `limit`, `remaining`, `reset` (Unix seconds)
     * and `scope`. Null before the first such response.
     */
    public function getLastRateLimit(): ?RateLimitInfo
    {
        return $this->httpClient->getLastRateLimit();
    }

    /**
     * Reset the circuit breaker to closed state.
     *
     * Useful when you know the service has recovered and want to immediately
     * resume normal operation without waiting for the timeout.
     */
    public function resetCircuitBreaker(): void
    {
        $this->httpClient->getCircuitBreaker()->reset();
    }

    /**
     * Get circuit breaker stats (parity with Node/Python).
     *
     * @return array{state: string, failureCount: int, successCount: int, openedAt: float|null, timeout: float}
     */
    public function getCircuitBreakerStats(): array
    {
        $cb = $this->httpClient->getCircuitBreaker();

        return [
            'state' => $cb->getState(),
            'failureCount' => $cb->getFailureCount(),
            'successCount' => $cb->getSuccessCount(),
            'openedAt' => $cb->getOpenedAt(),
            'timeout' => $this->options->circuitBreaker->timeout,
        ];
    }

    /**
     * Lazily create a gRPC client (parity with Node/Python `client.grpc`).
     *
     * Without options it uses `ClientOptions`: the API key, which gRPC requires,
     * `requestTimeout` (at least 5 seconds) as the deadline of each call, and `grpcAddress` (with TLS;
     * on localhost only when the server there speaks it). The hosted address is the default only when `baseUrl`
     * is the hosted API too; otherwise the key of your own server would be sent
     * there. Other options than before replace the current gRPC client.
     *
     * @throws RuntimeException without an API key, without a `grpcAddress` for a custom `baseUrl`,
     *                          or without the grpc and protobuf extensions
     */
    public function grpc(?GrpcOptions $options = null): SpooledGrpcClient
    {
        if ($this->grpcClient !== null && ($options === null || $options == $this->grpcOptions)) {
            return $this->grpcClient;
        }

        $options ??= $this->defaultGrpcOptions();
        $client = new SpooledGrpcClient($options, $this->logger);
        // Fails here, not at the first call, when the extensions are missing.
        $client->getQueueClient();

        $this->grpcClient?->close();
        $this->grpcOptions = $options;

        return $this->grpcClient = $client;
    }

    private function defaultGrpcOptions(): GrpcOptions
    {
        $apiKey = $this->options->apiKey;
        if ($apiKey === null || $apiKey === '') {
            throw new RuntimeException('gRPC client requires an API key (set ClientOptions::$apiKey)');
        }

        $address = $this->options->grpcAddress;
        if ($address === null) {
            $host = static fn (string $url): string => strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($host($this->options->baseUrl) !== $host(ClientOptions::DEFAULT_BASE_URL)) {
                throw new RuntimeException(
                    'Set ClientOptions::$grpcAddress: baseUrl is not the hosted API, and its key must not be sent there',
                );
            }
            $address = 'grpc.spooled.cloud:443';
        }

        // These calls had no deadline. A short requestTimeout, meant for a web page,
        // must not cut off a complete or fail that is just slow.
        $timeout = max(self::MIN_GRPC_TIMEOUT_SECONDS, $this->options->requestTimeout);
        $options = new GrpcOptions(address: $address, apiKey: $apiKey, timeout: $timeout);

        return $options->isLocalhost() && !self::localServerUsesTls($address)
            ? new GrpcOptions(address: $address, apiKey: $apiKey, secure: false, timeout: $timeout)
            : $options;
    }

    /**
     * A local server normally has no TLS, and connecting with it failed. But TLS
     * was the default, so a program may rely on it with a certificate authority of
     * its own: ask the server, with a handshake that trusts any certificate.
     */
    private static function localServerUsesTls(string $address): bool
    {
        if (in_array('ssl', stream_get_transports(), true)) {
            $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]]);
            $socket = @stream_socket_client("ssl://{$address}", $errno, $error, self::LOCAL_PROBE_SECONDS, STREAM_CLIENT_CONNECT, $context);
            if ($socket !== false) {
                fclose($socket);

                return true;
            }
            if ($errno === 0) {
                return false; // Connected, but the other side does not speak TLS.
            }
        }

        // It cannot be asked just now. TLS to localhost needs root certificates of
        // one's own, because no public authority signs that name. The first gRPC
        // client of a process sets the public ones, so only before that is a set
        // of certificates the program's.
        $credentials = 'Grpc\\ChannelCredentials';

        return (string) getenv('GRPC_DEFAULT_SSL_ROOTS_FILE_PATH') !== ''
            || (!class_exists('Grpc\\BaseStub', false)
                && method_exists($credentials, 'isDefaultRootsPemSet')
                && $credentials::isDefaultRootsPemSet());
    }

    /**
     * Lazily create unified realtime client (parity with Node/Python realtime helper).
     *
     * The realtime transports own their credentials and never touch the REST
     * client: SSE authenticates with the API key (or a JWT you set yourself),
     * and the WebSocket, which accepts only a JWT, gets one minted by exchanging
     * the API key. That JWT is cached privately, refreshed shortly before it
     * expires, and re-checked on every reconnect. A WebSocket close 1008 passes
     * true so the cache is dropped and the API key is logged in again: a
     * session can be revoked while the JWT is still inside its lifetime. The
     * REST bearer stays the API key, so a daemon that called realtime() does
     * not start getting 401s when the short-lived JWT expires. No network call
     * is made until a transport connects.
     */
    public function realtime(): SpooledRealtime
    {
        if ($this->realtimeClient !== null) {
            return $this->realtimeClient;
        }

        $this->realtimeClient = new SpooledRealtime(
            $this->options,
            $this->logger,
            // Optional argument: true after WebSocket close 1008.
            wsTokenProvider: fn (bool $forceRefresh = false): ?string => $this->resolveRealtimeAccessToken($forceRefresh),
            accessTokenProvider: fn (): ?string => $this->callerAccessToken(),
        );

        return $this->realtimeClient;
    }

    /**
     * The JWT the caller supplied, via ClientOptions or setAccessToken(), if any.
     */
    private function callerAccessToken(): ?string
    {
        // The REST client's token first: it is the current one.
        foreach ([$this->httpClient->getAccessToken(), $this->options->accessToken] as $token) {
            if ($token !== null && $token !== '') {
                return $token;
            }
        }

        return null;
    }

    /**
     * Determine the JWT to use for the realtime data plane.
     *
     * Preference order:
     *  1. A JWT the caller supplied is caller-owned and used verbatim. A forced
     *     refresh does not replace it: the caller owns that credential.
     *  2. Otherwise, if an API key is configured, exchange it for a (cached) JWT.
     *     `$forceRefresh` drops that cache and logs in again.
     */
    private function resolveRealtimeAccessToken(bool $forceRefresh = false): ?string
    {
        $caller = $this->callerAccessToken();
        if ($caller !== null) {
            return $caller;
        }

        $apiKey = $this->options->apiKey;
        if ($apiKey !== null && $apiKey !== '') {
            return $this->exchangeApiKeyForToken($apiKey, $forceRefresh);
        }

        return null;
    }

    /**
     * Exchange the API key for a realtime JWT, reusing the cached JWT until it
     * approaches expiry. The JWT is kept in this object only; it is never set on
     * the REST client.
     *
     * The JWT `exp` claim is read by base64-decoding the payload segment without
     * verifying the signature; the token is considered expired
     * self::TOKEN_EXPIRY_LEEWAY_SECONDS early. A fresh login is performed when
     * no JWT is cached, the cached one is at or near expiry, or `$forceRefresh`
     * is set (WebSocket close 1008: the session was revoked while the JWT was
     * still inside its lifetime).
     */
    private function exchangeApiKeyForToken(string $apiKey, bool $forceRefresh = false): string
    {
        if ($forceRefresh) {
            // The server rejected this JWT before its exp. Leaving it cached
            // would present the same string again and the reconnect would stop.
            $this->cachedRealtimeToken = null;
            $this->cachedRealtimeTokenExpiresAt = null;
        }

        if (
            $this->cachedRealtimeToken !== null
            && $this->cachedRealtimeTokenExpiresAt !== null
            && $this->cachedRealtimeTokenExpiresAt - self::TOKEN_EXPIRY_LEEWAY_SECONDS > time()
        ) {
            return $this->cachedRealtimeToken;
        }

        $tokens = $this->auth->login($apiKey);

        $this->cachedRealtimeToken = $tokens->accessToken;
        $this->cachedRealtimeTokenExpiresAt = $this->decodeJwtExpiry($tokens->accessToken)
            ?? ($tokens->expiresIn !== null ? time() + $tokens->expiresIn : null);

        // Deliberately NOT stored on the HTTP client: that would replace the
        // API key as the REST bearer with this short-lived JWT.
        return $tokens->accessToken;
    }

    /**
     * Read the `exp` claim (unix seconds) from a JWT without verifying its signature.
     *
     * Returns null when the token is not a decodable JWT or has no numeric `exp`.
     */
    private function decodeJwtExpiry(string $token): ?int
    {
        $parts = explode('.', $token);
        if (count($parts) < 2) {
            return null;
        }

        $payload = $this->base64UrlDecode($parts[1]);
        if ($payload === null) {
            return null;
        }

        try {
            /** @var mixed $claims */
            $claims = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($claims) || !isset($claims['exp']) || !is_numeric($claims['exp'])) {
            return null;
        }

        return (int) $claims['exp'];
    }

    /**
     * Decode a base64url segment (JWT parts use base64url without padding).
     */
    private function base64UrlDecode(string $segment): ?string
    {
        $remainder = strlen($segment) % 4;
        if ($remainder !== 0) {
            $segment .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($segment, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * Close/cleanup any optional clients (gRPC / realtime).
     */
    public function close(): void
    {
        $this->realtimeClient?->stop();
        $this->realtimeClient = null;

        $this->grpcClient?->close();
        $this->grpcClient = null;
        $this->grpcOptions = null;
    }
}
