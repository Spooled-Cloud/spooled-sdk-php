<?php

declare(strict_types=1);

namespace Spooled\Resources;

use Spooled\Errors\ConflictError;
use Spooled\Errors\NotFoundError;
use Spooled\Errors\SpooledError;
use Spooled\Http\HttpClient;
use Spooled\Types\Job;
use Spooled\Types\JobStatus;
use Spooled\Util\PathSegment;

/**
 * Base class for API resources.
 */
abstract class BaseResource
{
    public function __construct(
        protected readonly HttpClient $httpClient,
    ) {
    }

    /**
     * Send a DELETE. It is retried after a lost answer, and when the first
     * attempt had already deleted the row the retry finds nothing: that is the
     * outcome the caller asked for, not a failure.
     *
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    protected function deleteRow(string $path, array $query = [], array $headers = []): array
    {
        try {
            return $this->httpClient->delete($path, $query, $headers);
        } catch (NotFoundError $e) {
            if ($this->httpClient->wasAnswerLost() && !$e->isForeignAnswer()) {
                return [];
            }

            throw $e;
        }
    }

    /**
     * Cancel a job and return the cancelled row (the DELETE answers 204).
     *
     * @param array<string, string> $headers
     */
    protected function cancelAndFetch(string $jobId, array $headers = []): Job
    {
        $path = 'jobs/' . PathSegment::id($jobId, 'job id');
        $refusal = null;

        try {
            $this->httpClient->delete($path, [], $headers);
        } catch (ConflictError $e) {
            // The retry of a DELETE whose answer was lost: only "pending" and
            // "scheduled" can be cancelled, so the second attempt is refused.
            if (!$this->httpClient->wasAnswerLost() || $e->isForeignAnswer()) {
                throw $e;
            }
            $refusal = $e;
        }

        $job = Job::fromArray(self::requireOne($this->httpClient->get($path, [], $headers), 'id'));
        if ($refusal !== null && $job->status !== JobStatus::CANCELLED->value) {
            throw $refusal;
        }

        return $job;
    }

    /**
     * The answer, if it holds a value under one of the names.
     *
     * An empty 200 from something between this client and the API used to become
     * a job, a worker or a schedule with an empty id that looked created.
     *
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     * @throws SpooledError `INVALID_RESPONSE` when it holds none
     */
    protected static function requireOne(array $response, string ...$names): array
    {
        foreach ($names as $name) {
            if (is_string($response[$name] ?? null) && $response[$name] !== '') {
                return $response;
            }
        }

        throw SpooledError::invalidResponse(200, "it has no {$names[0]}");
    }
}
