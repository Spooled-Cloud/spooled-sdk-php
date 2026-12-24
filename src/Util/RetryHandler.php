<?php

declare(strict_types=1);

namespace Spooled\Util;

use GuzzleHttp\Exception\TransferException;
use Psr\Log\LoggerInterface;
use Spooled\Config\RetryConfig;
use Spooled\Errors\NetworkError;
use Spooled\Errors\RateLimitError;
use Spooled\Errors\ServerError;
use Spooled\Errors\SpooledError;
use Spooled\Errors\TimeoutError;
use Throwable;

/**
 * Handles retry logic with exponential backoff.
 */
final class RetryHandler
{
    /** @var array<string> HTTP methods that are safe to retry */
    private const IDEMPOTENT_METHODS = ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'];

    /** @var array<int> HTTP status codes that should be retried */
    private const RETRYABLE_STATUS_CODES = [408, 429, 500, 502, 503, 504];

    /** `Retry-After` counts whole seconds: this much is waited for even with a tiny `maxDelay`. */
    private const MIN_SERVER_WAIT_SECONDS = 5.0;

    public function __construct(
        private readonly RetryConfig $config,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Execute a callable with retry logic.
     *
     * @template T
     * @param callable(): T $fn
     * @param string $method HTTP method
     * @param bool $forceRetry Force retries even for non-idempotent methods
     * @param bool $urgent The call must arrive before a lease ends: wait at most `maxDelay` whatever the
     *                     server asks for, and never give up because of a long `Retry-After`
     * @return T
     */
    public function execute(callable $fn, string $method = 'GET', bool $forceRetry = false, bool $urgent = false): mixed
    {
        $attempt = 0;
        // What the retry settings may wait altogether also bounds the waits the
        // server asks for. Beyond it the caller gets the error, with its
        // `retryAfter`, instead of a call that seems to hang.
        $longestWait = max(self::MIN_SERVER_WAIT_SECONDS, $this->config->maxDelay * $this->config->maxRetries);

        while (true) {
            try {
                return $fn();
            } catch (Throwable $e) {
                if (!$this->shouldRetry($e, $method, $attempt, $forceRetry, $urgent)) {
                    throw $e;
                }

                // In full: an attempt before the time the server named is refused again.
                $retryAfter = $this->getRetryAfter($e);
                if ($urgent || $retryAfter === null || $retryAfter <= 0) {
                    $delay = $this->config->calculateDelay($attempt, $retryAfter);
                } else {
                    $delay = $retryAfter;
                    $longestWait -= $delay;
                    if ($longestWait < 0) {
                        throw $e;
                    }
                }

                $this->logger?->warning('Request failed, retrying', [
                    'attempt' => $attempt + 1,
                    'max_retries' => $this->config->maxRetries,
                    'delay' => $delay,
                    'error' => $e->getMessage(),
                ]);

                $this->sleep($delay);
                $attempt++;
            }
        }
    }

    /**
     * Check if a request should be retried.
     */
    public function shouldRetry(
        Throwable $error,
        string $method,
        int $attempt,
        bool $forceRetry = false,
        bool $urgent = false,
    ): bool {
        // Check max retries
        if (!$this->config->shouldRetry($attempt)) {
            return false;
        }

        // Check if method is idempotent (or forced)
        if (!$forceRetry && !$this->isIdempotentMethod($method)) {
            return false;
        }

        // Check if error is retryable
        return $this->isRetryableError($error, $urgent);
    }

    /**
     * Check if an HTTP method is idempotent.
     */
    public function isIdempotentMethod(string $method): bool
    {
        return in_array(strtoupper($method), self::IDEMPOTENT_METHODS, true);
    }

    /**
     * Check if an error is retryable.
     *
     * @param bool $urgent An acknowledgement: the API answered here when the job was claimed
     */
    public function isRetryableError(Throwable $error, bool $urgent = false): bool
    {
        // A plan limit does not clear by waiting; retrying only stalls the caller.
        if ($error instanceof RateLimitError && $error->isQuotaExceeded()) {
            return false;
        }

        // HttpClient wraps every Guzzle transport failure in NetworkError /
        // TimeoutError (statusCode 0) before it reaches this handler, so the
        // raw Guzzle checks below never see them. A NetworkError built from
        // anything but a transport failure ("Unexpected error": an encoding
        // or programming error) is not worth repeating.
        if ($error instanceof TimeoutError) {
            return true;
        }
        if ($error instanceof NetworkError) {
            return $error->getPrevious() instanceof TransferException;
        }

        // Network errors are retryable
        if ($error instanceof \Psr\Http\Client\NetworkExceptionInterface) {
            return true;
        }

        // Timeout errors are retryable
        if ($error instanceof \GuzzleHttp\Exception\TransferException &&
            str_contains($error->getMessage(), 'timed out')) {
            return true;
        }

        // Check status code for SpooledError
        if ($error instanceof SpooledError) {
            // A proxy's 404 while the API restarts is an outage like its 502. A page
            // with status 200 is one too, but only an acknowledgement is worth
            // the wait: more often it means that baseUrl is wrong.
            return in_array($error->statusCode, self::RETRYABLE_STATUS_CODES, true)
                || ($error->isForeignAnswer()
                    && ($urgent || $error->statusCode >= 300)
                    && $error->isTemporary($urgent));
        }

        // Check for Guzzle HTTP errors
        if ($error instanceof \GuzzleHttp\Exception\RequestException) {
            // Guzzle 8 has it only on the subclasses that carry a response.
            $response = method_exists($error, 'getResponse') ? $error->getResponse() : null;
            if ($response !== null) {
                return in_array($response->getStatusCode(), self::RETRYABLE_STATUS_CODES, true);
            }

            // No response means connection failed - retryable
            return true;
        }

        return false;
    }

    /**
     * Get retry-after value from error.
     */
    private function getRetryAfter(Throwable $error): ?float
    {
        if ($error instanceof RateLimitError || $error instanceof ServerError) {
            return $error->retryAfter;
        }

        if ($error instanceof \GuzzleHttp\Exception\RequestException) {
            // Guzzle 8 has it only on the subclasses that carry a response.
            $response = method_exists($error, 'getResponse') ? $error->getResponse() : null;
            if ($response !== null && $response->hasHeader('Retry-After')) {
                $value = $response->getHeader('Retry-After')[0];

                // Check if it's a date or seconds
                if (is_numeric($value)) {
                    return (float) $value;
                }

                // Parse as HTTP date
                $timestamp = strtotime($value);
                if ($timestamp !== false) {
                    return max(0, $timestamp - time());
                }
            }
        }

        return null;
    }

    /**
     * Sleep for the specified duration.
     */
    private function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) ($seconds * 1_000_000));
        }
    }
}
