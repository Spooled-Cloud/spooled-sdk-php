<?php

declare(strict_types=1);

namespace Spooled\Errors;

use Exception;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use JsonException;
use Throwable;

/**
 * Base exception for all Spooled SDK errors.
 */
class SpooledError extends Exception
{
    /** HTTP status code */
    public readonly int $statusCode;

    /** Error code from API */
    public readonly ?string $errorCode;

    /** Error details */
    public readonly array $details;

    /** Request ID for debugging */
    public readonly ?string $requestId;

    /** Raw response body */
    public readonly ?string $rawBody;

    /** The answer came from something between this client and the API. */
    private bool $foreign = false;

    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $message,
        int $statusCode = 0,
        ?string $errorCode = null,
        array $details = [],
        ?string $requestId = null,
        ?string $rawBody = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
        $this->statusCode = $statusCode;
        $this->errorCode = $errorCode;
        $this->details = $details;
        $this->requestId = $requestId;
        $this->rawBody = $rawBody;
    }

    /**
     * Create an error from an HTTP response.
     *
     * @param int $statusCode
     * @param string $body
     * @param array<string, string|string[]> $headers
     */
    public static function fromResponse(int $statusCode, string $body, array $headers = []): self
    {
        $requestId = self::extractHeader($headers, 'X-Request-Id');
        $data = self::parseBody($body);

        // Proxies and gateways answer with shapes of their own ({"error": {...}},
        // a numeric code, details as text). They must not hide the status.
        $nested = is_array($data['error'] ?? null) ? $data['error'] : [];
        $message = self::firstText($data['message'] ?? null, $data['error'] ?? null, $nested['message'] ?? null)
            ?? "HTTP error {$statusCode}";
        $code = self::firstText($data['code'] ?? null, $nested['code'] ?? null);
        $details = $data['details'] ?? [];
        if (!is_array($details)) {
            $details = ['details' => $details];
        }

        // Map status code to specific error type
        $error = match ($statusCode) {
            401 => new AuthenticationError($message, $code, $details, $requestId, $body),
            403 => new AuthorizationError($message, $code, $details, $requestId, $body),
            404 => new NotFoundError($message, $code, $details, $requestId, $body),
            409 => new ConflictError($message, $code, $details, $requestId, $body),
            413 => new PayloadTooLargeError($message, $code, $details, $requestId, $body),
            // The production backend returns 400 (not 422) for job/queue
            // validation failures ({"code":"VALIDATION_ERROR"}); both statuses
            // map to ValidationError, matching the Go SDK. The real status is
            // preserved so callers can still inspect statusCode.
            400, 422 => new ValidationError($message, $code, $details, $requestId, $body, statusCode: $statusCode),
            429 => self::createRateLimitError($message, $code, $details, $requestId, $body, $headers),
            default => $statusCode >= 500
                ? new ServerError($message, $statusCode, $code, $details, $requestId, $body, null, self::parseRetryAfter($headers))
                : new self($message, $statusCode, $code, $details, $requestId, $body),
        };

        // Every answer below /api/v1 names the API version, and every error has a
        // body with a `code` and a `message`. One of the two is enough: servers
        // before 0.1.114 answered some errors as text, and the head of an answer
        // can arrive without its body.
        $error->foreign = self::extractHeader($headers, 'X-Api-Version') === null
            && !(is_string($data['code'] ?? null) && is_string($data['message'] ?? null));

        return $error;
    }

    /**
     * A 2xx answer that is not what the API sends for this call.
     *
     * @internal
     */
    public static function invalidResponse(int $statusCode, string $reason, ?string $body = null): self
    {
        $error = new self(
            "The answer (HTTP {$statusCode}) did not come from the Spooled API: {$reason}. "
            . 'Check baseUrl and any proxy in between.',
            $statusCode,
            'INVALID_RESPONSE',
            rawBody: $body,
        );
        $error->foreign = true;

        return $error;
    }

    /**
     * A redirect as an error that names its target.
     *
     * @internal
     */
    public static function redirect(int $statusCode, string $location, string $requested): self
    {
        $target = null;
        if ($location !== '') {
            try {
                // Without user info and query: they can hold a credential.
                $target = (string) UriResolver::resolve(new Uri($requested), new Uri($location))
                    ->withUserInfo('')->withQuery('')->withFragment('');
            } catch (Throwable) {
                // Not a URL: the message does without it.
            }
        }

        $error = new self(
            "The API answered with a redirect (HTTP {$statusCode})" . ($target !== null ? " to {$target}" : '') . '. '
            . 'Redirects are not followed; set baseUrl to the final address of the API.',
            $statusCode,
            'REDIRECT',
            $target !== null ? ['location' => $target] : [],
        );
        $error->foreign = true;

        return $error;
    }

    private static function firstText(mixed ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) || is_int($candidate) || is_float($candidate)) {
                return (string) $candidate;
            }
        }

        return null;
    }

    /**
     * Create a RateLimitError from response headers.
     *
     * @param array<string, string|string[]> $headers
     * @param array<string, mixed> $details
     */
    private static function createRateLimitError(
        string $message,
        ?string $code,
        array $details,
        ?string $requestId,
        string $body,
        array $headers,
    ): RateLimitError {
        $limit = self::extractHeader($headers, 'X-RateLimit-Limit');
        $remaining = self::extractHeader($headers, 'X-RateLimit-Remaining');
        $reset = self::extractHeader($headers, 'X-RateLimit-Reset');
        $scope = self::extractHeader($headers, 'X-RateLimit-Scope');

        return new RateLimitError(
            message: $message,
            errorCode: $code,
            details: $details,
            requestId: $requestId,
            rawBody: $body,
            retryAfter: self::parseRetryAfter($headers),
            limit: $limit !== null ? (int) $limit : null,
            remaining: $remaining !== null ? (int) $remaining : null,
            reset: $reset !== null ? (int) $reset : null,
            scope: $scope !== null && $scope !== '' ? $scope : null,
        );
    }

    /**
     * Parse the response body as JSON.
     *
     * @return array<string, mixed>
     */
    private static function parseBody(string $body): array
    {
        if ($body === '') {
            return [];
        }

        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

            return is_array($data) ? $data : [];
        } catch (JsonException) {
            return ['message' => $body];
        }
    }

    /**
     * Extract a header value.
     *
     * @param array<string, string|string[]> $headers
     */
    private static function extractHeader(array $headers, string $name): ?string
    {
        // Headers might be lowercase or original case
        foreach ($headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return is_array($value) ? ($value[0] ?? null) : $value;
            }
        }

        return null;
    }

    /**
     * Parse Retry-After header.
     *
     * @param array<string, string|string[]> $headers
     */
    private static function parseRetryAfter(array $headers): ?float
    {
        $value = self::extractHeader($headers, 'Retry-After');

        if ($value === null) {
            return null;
        }

        // Check if it's seconds or HTTP date
        if (is_numeric($value)) {
            return max(0.0, (float) $value);
        }

        // Parse as HTTP date
        $timestamp = strtotime($value);

        return $timestamp !== false ? (float) max(0, $timestamp - time()) : null;
    }

    /**
     * Whether this answer came from something between this client and the API: a
     * proxy or load balancer that has no backend just now, a login page.
     *
     * Its status says nothing about the job, the key or the id of the call. A
     * router answers 404 for every address while the API restarts, and that is
     * a `NotFoundError` too.
     */
    public function isForeignAnswer(): bool
    {
        return $this->foreign;
    }

    /**
     * Whether the error says nothing about the request itself, so that the same
     * call may succeed a moment later: no answer, a timeout, 408, a rate limit
     * (not a plan quota), 5xx, or an answer that did not come from the API.
     *
     * @internal
     * @param bool $reachedBefore The API has answered at this address before. A redirect is then an outage;
     *                            otherwise `baseUrl` is wrong, and trying again does not repair that.
     */
    public function isTemporary(bool $reachedBefore = false): bool
    {
        if ($this instanceof RateLimitError) {
            return !$this->isQuotaExceeded();
        }

        if ($this->foreign && $this->statusCode >= 300) {
            // Too large for the proxy (body, address, headers): it stays too large.
            return !in_array($this->statusCode, [413, 414, 431], true)
                && ($reachedBefore || $this->errorCode !== 'REDIRECT');
        }

        return $this instanceof NetworkError
            || $this instanceof TimeoutError
            || $this->statusCode === 408
            || $this->statusCode >= 500
            || $this->errorCode === 'INVALID_RESPONSE';
    }

    /**
     * Get error as array for logging/debugging.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'message' => $this->getMessage(),
            'statusCode' => $this->statusCode,
            'errorCode' => $this->errorCode,
            'details' => $this->details,
            'requestId' => $this->requestId,
        ];
    }
}
