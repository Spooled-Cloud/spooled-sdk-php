<?php

declare(strict_types=1);

namespace Spooled\Http;

use DateTimeInterface;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Spooled\Config\ClientOptions;
use Spooled\Errors\NetworkError;
use Spooled\Errors\SpooledError;
use Spooled\Errors\TimeoutError;
use Spooled\Types\RateLimitInfo;
use Spooled\Util\BaseUrl;
use Spooled\Util\Casing;
use Spooled\Util\CircuitBreaker;
use Spooled\Util\ListQuery;
use Spooled\Util\RetryHandler;
use stdClass;
use Throwable;

/**
 * HTTP client for making API requests.
 */
class HttpClient
{
    /**
     * Calls that keep a worker's jobs and its registration alive. They pass an
     * open circuit breaker: each is fenced by the lease and must arrive before
     * the lease ends, and an open breaker used to throw away the result of a
     * finished job, which then ran a second time.
     */
    private const LEASE_CALLS = '~^(?:jobs/[^/]+/(?:complete|fail|heartbeat|release)|workers/[^/]+/heartbeat)$~';

    /**
     * A worker sends it all the time, so it goes over the open connection. If cURL
     * repeats it, the jobs of the first claim come back when their lease ends, as
     * after any claim whose answer is lost.
     */
    private const CLAIM = 'jobs/claim';

    /** cURL errors raised before the request was sent: proxy, DNS, connect, TLS handshake. */
    private const NOT_SENT = [5, 6, 7, 35];

    private const CURL_TIMED_OUT = 28;

    private readonly GuzzleClient $guzzle;

    private readonly CircuitBreaker $circuitBreaker;

    private readonly RetryHandler $retryHandler;

    private readonly LoggerInterface $logger;

    private ?string $accessToken;

    private ?string $refreshToken;

    /**
     * Headers of the most recent HTTP response (lower-cased name => first
     * value). Empty while a request is in flight or when it got no response.
     *
     * @var array<string, string>
     */
    private array $lastResponseHeaders = [];

    /** Rate-limit headers of the most recent response that carried them. */
    private ?RateLimitInfo $lastRateLimit = null;

    /** Some attempt of the most recent request got no answer that settles it. */
    private bool $answerLost = false;

    /**
     * @param callable|null $handler Guzzle handler to send requests with (tests, custom transports)
     */
    public function __construct(
        private readonly ClientOptions $options,
        ?LoggerInterface $logger = null,
        ?callable $handler = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
        $this->accessToken = $options->accessToken;
        $this->refreshToken = $options->refreshToken;

        $this->guzzle = new GuzzleClient(array_filter(['handler' => $handler]) + [
            // With the slash, a path in the base URL (a reverse proxy prefix) is kept.
            'base_uri' => $this->baseUri(),
            // A redirect would carry X-Admin-Key and other custom headers to the
            // new host, and turn a POST into a GET that seems to succeed.
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::CONNECT_TIMEOUT => $options->connectTimeout,
            RequestOptions::TIMEOUT => $options->requestTimeout,
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::HEADERS => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'User-Agent' => $options->userAgent,
            ],
        ]);

        $this->circuitBreaker = new CircuitBreaker($options->circuitBreaker);
        $this->retryHandler = new RetryHandler($options->retry, $this->logger);
    }

    /**
     * Make a GET request.
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public function get(
        string $path,
        array $query = [],
        array $headers = [],
        bool $skipApiPrefix = false,
    ): array {
        return $this->request('GET', $path, query: $query, headers: $headers, skipApiPrefix: $skipApiPrefix);
    }

    /**
     * Make a POST request.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public function post(
        string $path,
        ?array $body = null,
        array $query = [],
        array $headers = [],
        bool $skipApiPrefix = false,
        bool $forceRetry = false,
    ): array {
        return $this->request('POST', $path, $body, $query, $headers, $skipApiPrefix, $forceRetry);
    }

    /**
     * A POST that is sent once and takes at most this many seconds, for a
     * caller with a deadline.
     *
     * @internal
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function postWithin(string $path, array $body, float $seconds): array
    {
        return $this->request('POST', $path, $body, timeout: $seconds);
    }

    /**
     * An idempotent POST that is sent once, for a caller that repeats it itself
     * and has to know when each attempt leaves.
     *
     * @internal
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function postOnce(string $path, array $body): array
    {
        return $this->request('POST', $path, $body, forceRetry: true, once: true);
    }

    /**
     * Make a PUT request.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public function put(
        string $path,
        ?array $body = null,
        array $query = [],
        array $headers = [],
        bool $skipApiPrefix = false,
    ): array {
        return $this->request('PUT', $path, $body, $query, $headers, $skipApiPrefix);
    }

    /**
     * Make a PATCH request.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public function patch(
        string $path,
        ?array $body = null,
        array $query = [],
        array $headers = [],
        bool $skipApiPrefix = false,
    ): array {
        return $this->request('PATCH', $path, $body, $query, $headers, $skipApiPrefix);
    }

    /**
     * Make a DELETE request.
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public function delete(
        string $path,
        array $query = [],
        array $headers = [],
        bool $skipApiPrefix = false,
    ): array {
        return $this->request('DELETE', $path, query: $query, headers: $headers, skipApiPrefix: $skipApiPrefix);
    }

    /**
     * Make a raw request and return the response body as string.
     *
     * Credentials travel in the `Authorization` header only. The API rejects
     * credentials passed as query parameters, and a query string is recorded by
     * proxy and CDN access logs, tracing spans, browser history and the
     * `Referer` header, so no credential is ever appended to the URL.
     *
     * @param array<string, string> $headers
     */
    public function getRaw(
        string $path,
        array $headers = [],
        bool $skipApiPrefix = false,
    ): string {
        $url = $this->buildUrl($path, $skipApiPrefix);
        $allHeaders = $this->buildHeaders($headers);

        return $this->circuitBreaker->execute(
            fn (): string => $this->retryHandler->execute(
                fn (): string => $this->exchange('GET', $url, [RequestOptions::HEADERS => $allHeaders])[1],
            ),
        );
    }

    /**
     * Get the current access token.
     */
    public function getAccessToken(): ?string
    {
        return $this->accessToken;
    }

    /**
     * Update the access token.
     */
    public function setAccessToken(string $token): void
    {
        $this->accessToken = $token;
    }

    /**
     * Update the refresh token.
     */
    public function setRefreshToken(string $token): void
    {
        $this->refreshToken = $token;
    }

    /**
     * Get the current refresh token.
     */
    public function getRefreshToken(): ?string
    {
        return $this->refreshToken;
    }

    /**
     * Headers of the most recent HTTP response, keyed by lower-cased name
     * (first value of each). Empty when the last request got no response.
     *
     * @return array<string, string>
     */
    public function getLastResponseHeaders(): array
    {
        return $this->lastResponseHeaders;
    }

    /**
     * One header of the most recent HTTP response (case-insensitive name).
     */
    public function getLastResponseHeader(string $name): ?string
    {
        return $this->lastResponseHeaders[strtolower($name)] ?? null;
    }

    /**
     * The `X-RateLimit-*` values of the most recent response that carried
     * them (success or error), or null before any such response.
     */
    public function getLastRateLimit(): ?RateLimitInfo
    {
        return $this->lastRateLimit;
    }

    /**
     * Whether an attempt of the most recent request may have been carried out
     * although its answer never arrived (a dropped connection, a timeout, a
     * 5xx). A later attempt is then refused because of the first one: a
     * completed job is "already completed", a deleted row is not found.
     *
     * @internal
     */
    public function wasAnswerLost(): bool
    {
        return $this->answerLost;
    }

    /**
     * Raise now what sending this body would raise. For a call that takes several
     * requests, of which none may leave when a later one cannot.
     *
     * @internal
     * @param array<string, mixed> $body
     * @throws InvalidArgumentException when the body cannot be encoded
     */
    public function checkBody(array $body): void
    {
        $this->encodeBody($body);
    }

    /**
     * Tell the developer about arguments the API has no field for. It ignores
     * them, and an exception would break an application that works today: they go
     * to the client's logger and to PHP's deprecation handling, which frameworks
     * log and never show to users.
     *
     * @internal
     * @param array<array-key, mixed> $params
     * @param array<string, string> $unsupported Name => what to do instead
     */
    public function warnIgnored(string $call, array $params, array $unsupported): void
    {
        foreach ($unsupported as $name => $instead) {
            if (!isset($params[$name]) && !isset($params[Casing::toSnakeCase($name)])) {
                continue;
            }
            $message = "{$call}: '{$name}' has no effect. {$instead}";
            $this->logger->warning($message);
            @trigger_error('spooled-cloud/spooled: ' . $message, E_USER_DEPRECATED);
        }
    }

    /**
     * Get the circuit breaker instance.
     */
    public function getCircuitBreaker(): CircuitBreaker
    {
        return $this->circuitBreaker;
    }

    /**
     * Make an HTTP request.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function request(
        string $method,
        string $path,
        ?array $body = null,
        array $query = [],
        array $headers = [],
        bool $skipApiPrefix = false,
        bool $forceRetry = false,
        ?float $timeout = null,
        bool $once = false,
    ): array {
        $url = $this->buildUrl($path, $skipApiPrefix);
        $allHeaders = $this->buildHeaders($headers);

        // Convert request body keys to snake_case and encode once, up front. An
        // unencodable body (invalid UTF-8, NaN, recursion) is a caller error;
        // letting Guzzle encode it inside the retried callable surfaced it as a
        // NetworkError("Unexpected error") that looked like a transport failure.
        $options = [RequestOptions::HEADERS => $allHeaders];
        if ($body !== null) {
            $options[RequestOptions::BODY] = $this->encodeBody($body);
        }
        if ($timeout !== null) {
            $options[RequestOptions::TIMEOUT] = min($timeout, $this->options->requestTimeout);
            $options[RequestOptions::CONNECT_TIMEOUT] = min($timeout, $this->options->connectTimeout);
        }
        if ($query !== []) {
            $options[RequestOptions::QUERY] = Casing::keysToSnakeCase(self::datesToText($query));
        }

        if (!$forceRetry
            && !$this->retryHandler->isIdempotentMethod($method)
            && ltrim($path, '/') !== self::CLAIM
            && defined('CURLOPT_FRESH_CONNECT')) {
            // cURL repeats a request by itself when a kept-alive connection breaks
            // before the answer, and has no switch for that. It does so only on a
            // connection it has used before. The new one replaces the old one, or
            // each call would leave another open connection behind.
            $options['curl'] = [CURLOPT_FRESH_CONNECT => true, CURLOPT_MAXCONNECTS => 1];
        }

        $leaseCall = $method === 'POST' && preg_match(self::LEASE_CALLS, ltrim($path, '/')) === 1;
        $this->answerLost = false;
        $attempt = function () use ($method, $url, $options): array {
            try {
                [$status, $responseBody] = $this->exchange($method, $url, $options);

                return $this->parseResponse($status, $responseBody);
            } catch (SpooledError $e) {
                $this->answerLost = $this->answerLost || self::mayHaveBeenCarriedOut($e);

                throw $e;
            }
        };
        $send = $once
            ? $attempt
            : fn (): array => $this->retryHandler->execute($attempt, $method, $forceRetry, $leaseCall);

        return $leaseCall ? $send() : $this->circuitBreaker->execute($send);
    }

    /**
     * Send one request and return the status and the body of a 2xx answer.
     * Everything else is an exception.
     *
     * @param array<string, mixed> $options
     * @return array{int, string}
     */
    private function exchange(string $method, string $url, array $options): array
    {
        // Never let a failed attempt leave the previous response's headers behind.
        $this->lastResponseHeaders = [];

        try {
            $response = $this->guzzle->request($method, $url, $options);
            $status = $response->getStatusCode();
            $body = (string) $response->getBody();
        } catch (TransferException $e) {
            // The error number, not the wording: cURL changed "timed out" to
            // "Connection timeout after ..." for some of these.
            if (self::isTimeout($e)) {
                throw new TimeoutError('Request timed out: ' . $e->getMessage(), $this->options->requestTimeout, $e);
            }

            throw new NetworkError(
                ($e instanceof NetworkExceptionInterface ? 'Connection failed: ' : 'Request failed: ') . $e->getMessage(),
                $e,
            );
        } catch (Throwable $e) {
            throw new NetworkError('Unexpected error: ' . $e->getMessage(), $e);
        }

        $headers = $this->flattenHeaders($response->getHeaders());
        $this->recordResponse($headers);

        if ($status >= 400) {
            throw SpooledError::fromResponse($status, $body, $headers);
        }
        if ($status >= 300) {
            throw SpooledError::redirect($status, $response->getHeaderLine('Location'), $this->baseUri() . $url);
        }

        return [$status, $body];
    }

    /**
     * Whether the API may have carried out a request that ended like this.
     */
    private static function mayHaveBeenCarriedOut(SpooledError $error): bool
    {
        if ($error instanceof NetworkError) {
            $previous = $error->getPrevious();

            return $previous instanceof TransferException
                && !($previous instanceof ConnectException && self::failedBeforeSending($previous));
        }

        return $error instanceof TimeoutError || $error->statusCode === 408 || $error->statusCode >= 500;
    }

    private static function isTimeout(TransferException $e): bool
    {
        // Guzzle 8 has classes for it, Guzzle 7 only the cURL error number.
        return $e instanceof ConnectTimeoutException
            || $e instanceof NetworkTimeoutException
            || $e instanceof ResponseTimeoutException
            || self::curlError($e) === self::CURL_TIMED_OUT
            || str_contains($e->getMessage(), 'timed out');
    }

    private static function failedBeforeSending(ConnectException $e): bool
    {
        // Guzzle 8 throws it only while the connection is being set up, and no
        // longer says which cURL error it was.
        return !method_exists($e, 'getHandlerContext') || in_array(self::curlError($e), self::NOT_SENT, true);
    }

    /** The cURL error number, which Guzzle 7 passes on. */
    private static function curlError(TransferException $e): ?int
    {
        return method_exists($e, 'getHandlerContext') ? ($e->getHandlerContext()['errno'] ?? null) : null;
    }

    private function baseUri(): string
    {
        return BaseUrl::root($this->options->baseUrl) . '/';
    }

    /**
     * Write every `DateTimeInterface` as RFC 3339, the only form the API reads.
     * `json_encode()` would dump the object (`{"date": ..., "timezone": ...}`).
     * Opaque JSON of the caller (`payload`, `metadata`, ...) is left alone.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function datesToText(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && Casing::isOpaque($key)) {
                continue;
            }
            if ($value instanceof DateTimeInterface) {
                $data[$key] = ListQuery::rfc3339($value);
            } elseif (is_array($value)) {
                $data[$key] = self::datesToText($value);
            }
        }

        return $data;
    }

    /**
     * JSON-encode a request body.
     *
     * A top-level empty array is an empty JSON object (every endpoint takes an
     * object; `[]` was rejected), and so is an empty `metadata`, `settings` or
     * `custom_limits`, which are objects too. An empty `payload` stays `[]`: it
     * may be a list, so pass `new stdClass()` to send `{}`. Floats keep their
     * fraction (`1.0` stays `1.0`, not `1`).
     *
     * @param array<string, mixed> $body
     * @throws InvalidArgumentException when the body cannot be encoded
     */
    private function encodeBody(array $body): string
    {
        $body = Casing::keysToSnakeCase(self::datesToText($body));
        foreach (['metadata', 'settings', 'custom_limits'] as $key) {
            if (($body[$key] ?? null) === []) {
                $body[$key] = new stdClass();
            }
        }

        try {
            return json_encode(
                $body === [] ? new stdClass() : $body,
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Request body cannot be JSON-encoded: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Build the full URL for a request.
     */
    private function buildUrl(string $path, bool $skipApiPrefix): string
    {
        // Remove leading slash for consistency
        $path = ltrim($path, '/');

        // Add API prefix if not skipped
        if (!$skipApiPrefix && !str_starts_with($path, 'api/')) {
            $path = 'api/v1/' . $path;
        }

        return $path;
    }

    /**
     * Build headers for a request.
     *
     * @param array<string, string> $additionalHeaders
     * @return array<string, string>
     */
    private function buildHeaders(array $additionalHeaders = []): array
    {
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'User-Agent' => $this->options->userAgent,
        ];

        // Add custom headers from options
        foreach ($this->options->headers as $name => $value) {
            // Guzzle 8 refuses a number, which Guzzle 7 sent as text.
            $headers[$name] = is_int($value) || is_float($value) ? (string) $value : $value;
        }

        // Add auth header - Node/Python semantics:
        // - if accessToken is present, use it as Bearer
        // - else if apiKey is present, use it as Bearer
        if ($this->accessToken !== null && $this->accessToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->accessToken;
        } elseif ($this->options->apiKey !== null && $this->options->apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->options->apiKey;
        }

        // Add additional headers (can override defaults)
        foreach ($additionalHeaders as $name => $value) {
            $headers[$name] = $value;
        }

        return $headers;
    }

    /**
     * Make a raw POST request (sends body bytes as-is, skips casing conversion and JSON encoding).
     *
     * Used for webhook ingestion endpoints where signature verification depends on raw bytes.
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    public function postRaw(
        string $path,
        string $rawBody,
        array $query = [],
        array $headers = [],
        bool $skipApiPrefix = false,
    ): void {
        $url = $this->buildUrl($path, $skipApiPrefix);
        $allHeaders = $this->buildHeaders($headers);

        // Query keys should still be snake_case if present
        if ($query !== []) {
            $query = Casing::keysToSnakeCase($query);
        }

        $options = [
            RequestOptions::HEADERS => $allHeaders,
            RequestOptions::BODY => $rawBody,
        ];
        if ($query !== []) {
            $options[RequestOptions::QUERY] = $query;
        }

        $this->circuitBreaker->execute(
            fn (): array => $this->retryHandler->execute(
                fn (): array => $this->exchange('POST', $url, $options),
                'POST',
                true,
            ),
        );
    }

    /**
     * Parse the body of a 2xx answer as JSON and convert keys to camelCase.
     *
     * Several endpoints answer with an empty body. Anything else that is not a
     * JSON object or list did not come from the API (a login page, a proxy) and
     * used to look like a success with empty fields.
     *
     * Integers beyond PHP_INT_MAX become strings: as floats they lost digits.
     *
     * @return array<string, mixed>
     */
    private function parseResponse(int $status, string $body): array
    {
        $trimmed = trim($body);
        if ($trimmed === '' || $trimmed === 'null') {
            return [];
        }

        $data = json_decode($trimmed, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($data)) {
            throw SpooledError::invalidResponse($status, 'it is not a JSON object or list', $body);
        }

        return Casing::keysToCamelCase($data);
    }

    /**
     * Remember a response's headers and, when it carries them, its
     * `X-RateLimit-*` values.
     *
     * @param array<string, string> $headers
     */
    private function recordResponse(array $headers): void
    {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower((string) $name)] = $value;
        }
        $this->lastResponseHeaders = $lower;

        $rateLimit = RateLimitInfo::fromHeaders($lower);
        if ($rateLimit !== null) {
            $this->lastRateLimit = $rateLimit;
        }
    }

    /**
     * Flatten headers from Guzzle format to simple key-value.
     *
     * @param array<string, string[]> $headers
     * @return array<string, string>
     */
    private function flattenHeaders(array $headers): array
    {
        $result = [];

        foreach ($headers as $name => $values) {
            $result[$name] = $values[0] ?? '';
        }

        return $result;
    }
}
