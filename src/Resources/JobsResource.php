<?php

declare(strict_types=1);

namespace Spooled\Resources;

use DateTimeInterface;
use InvalidArgumentException;
use Spooled\Errors\ConflictError;
use Spooled\Errors\NotFoundError;
use Spooled\Errors\PayloadTooLargeError;
use Spooled\Errors\SpooledError;
use Spooled\Errors\ValidationError;
use Spooled\Http\HttpClient;
use Spooled\Types\BatchStatusResponse;
use Spooled\Types\BulkEnqueueResponse;
use Spooled\Types\ClaimJobsResult;
use Spooled\Types\CreateJobResult;
use Spooled\Types\Job;
use Spooled\Types\JobHistoryList;
use Spooled\Types\JobList;
use Spooled\Types\JobStats;
use Spooled\Types\JobStatus;
use Spooled\Util\FailureText;
use Spooled\Util\JsonText;
use Spooled\Util\ListQuery;
use Spooled\Util\PathSegment;

/**
 * Jobs resource for managing jobs in the queue.
 */
final class JobsResource extends BaseResource
{
    /** Jobs the API takes in one batch. */
    private const MAX_BATCH = 100;

    /** What the API takes for a whole batch only: name => [its name, minimum, maximum]. */
    private const BATCH_DEFAULTS = [
        'maxRetries' => ['max_retries', 0, 100],
        'timeoutSeconds' => ['timeout_seconds', 1, 86_400],
    ];

    /** Dead-letter queue operations */
    public readonly DlqOperations $dlq;

    public function __construct(HttpClient $httpClient)
    {
        parent::__construct($httpClient);
        $this->dlq = new DlqOperations($httpClient);
    }

    /**
     * Create a new job.
     *
     * Params: `queue` (or `queueName`) and `payload`, and the optional
     * `priority` (-100 to 100), `maxRetries`, `timeoutSeconds`, `scheduledAt`
     * (or `scheduledFor`) and `expiresAt` (a `DateTimeInterface` or an RFC 3339
     * string), `tags`, `parentJobId` (the job runs once that one has completed),
     * `idempotencyKey`, `completionWebhook` and `completionWebhookSecret`.
     *
     * @param array<string, mixed> $params
     */
    public function create(array $params): CreateJobResult
    {
        $this->httpClient->warnIgnored('jobs->create()', $params, [
            'metadata' => 'A job has no metadata: put the values into payload or tags.',
            'dependencies' => 'The job runs without waiting: use parentJobId, or workflows->create() for several.',
            'dependsOn' => 'The job runs without waiting: use parentJobId, or workflows->create() for several.',
        ]);

        // Map 'queue' to 'queueName' for API compatibility
        if (isset($params['queue']) && !isset($params['queueName'])) {
            $params['queueName'] = $params['queue'];
            unset($params['queue']);
        }
        // Map SDK alias scheduledFor → API scheduledAt
        if (isset($params['scheduledFor']) && !isset($params['scheduledAt'])) {
            $params['scheduledAt'] = $params['scheduledFor'];
            unset($params['scheduledFor']);
        }

        // POST is not retried by default (a lost response would duplicate the job).
        // With an idempotency key the server deduplicates, so a retry is safe.
        $idempotent = ($params['idempotencyKey'] ?? $params['idempotency_key'] ?? '') !== '';
        $response = $this->httpClient->post('jobs', $params, forceRetry: $idempotent);

        return CreateJobResult::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Create a job and return the full job object.
     *
     * @param array<string, mixed> $params
     */
    public function createAndGet(array $params): Job
    {
        $result = $this->create($params);

        return $this->get($result->id);
    }

    /**
     * Get a job by ID.
     */
    public function get(string $jobId): Job
    {
        $response = $this->httpClient->get('jobs/' . PathSegment::id($jobId, 'job id'));

        return Job::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * List jobs.
     *
     * Filters (all optional, combined with AND):
     *
     * - `queue` / `queueName`: one queue
     * - `status`: one status (`'failed'`), a comma list (`'failed,deadletter'`),
     *   or a list of strings / `JobStatus` cases (`['failed', 'deadletter']`)
     * - `q`: search text, case-insensitive; matches a job whose id starts with it
     *   or whose queue name or `payload.job_type` contains it
     * - `jobType`: exact `payload.job_type`
     * - `createdAfter` / `createdBefore`: RFC 3339 string or `DateTimeInterface`
     *   (created at or after / before that instant); anything else is a 400
     * - `tag`: one tag
     * - `limit` (1-100, default 50), `offset`, `orderBy`, `orderDir`
     *
     * `hasMore` on the result comes from the API's `X-Has-More` header.
     *
     * @param array{
     *     queue?: string,
     *     queueName?: string,
     *     status?: string|JobStatus|array<string|JobStatus>,
     *     q?: string,
     *     jobType?: string,
     *     createdAfter?: string|DateTimeInterface,
     *     createdBefore?: string|DateTimeInterface,
     *     tag?: string,
     *     limit?: int,
     *     offset?: int,
     *     orderBy?: string,
     *     orderDir?: string
     * }|array<string, mixed> $params
     */
    public function list(array $params = []): JobList
    {
        $params = ListQuery::jobFilters($params);
        $response = $this->httpClient->get('jobs', $params);

        // GET /jobs is a bare array; the X-Has-More header says whether another
        // page follows. The requested limit is the fallback for older servers.
        return JobList::fromArray(
            $response,
            isset($params['limit']) ? (int) $params['limit'] : null,
            ListQuery::hasMore($this->httpClient->getLastResponseHeader('X-Has-More')),
        );
    }

    /**
     * A job's recorded lifecycle events (`GET /jobs/{id}/history`).
     *
     * Params: `order` (`'asc'`, the default: oldest first; or `'desc'`),
     * `limit` (1-500, default 100) and `offset`. `hasMore` comes from the
     * API's `X-Has-More` header. A job of another organization, or one in a
     * queue outside the API key's scope, is a NotFoundError.
     *
     * @param array{order?: 'asc'|'desc', orderDir?: 'asc'|'desc', limit?: int, offset?: int}|array<string, mixed> $params
     */
    public function history(string $jobId, array $params = []): JobHistoryList
    {
        $response = $this->httpClient->get('jobs/' . PathSegment::id($jobId, 'job id') . '/history', $params);

        return JobHistoryList::fromArray(
            $response,
            isset($params['limit']) ? (int) $params['limit'] : null,
            ListQuery::hasMore($this->httpClient->getLastResponseHeader('X-Has-More')),
        );
    }

    /**
     * Cancel a pending or scheduled job.
     *
     * DELETE /jobs/{id} returns 204 with an empty body. Parsing that as a Job
     * produced id="" and status="pending". The cancelled row still exists, so
     * we fetch it.
     */
    public function cancel(string $jobId): Job
    {
        return $this->cancelAndFetch($jobId);
    }

    /**
     * Retry a failed or dead-lettered job.
     */
    public function retry(string $jobId): Job
    {
        $response = $this->httpClient->post('jobs/' . PathSegment::id($jobId, 'job id') . '/retry');

        return Job::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Boost job priority.
     *
     * @return array{jobId: string, oldPriority: int, newPriority: int}
     */
    public function boostPriority(string $jobId, int $priority): array
    {
        return $this->httpClient->put('jobs/' . PathSegment::id($jobId, 'job id') . '/priority', ['priority' => $priority]);
    }

    /**
     * Get job statistics.
     *
     * @param array<string, mixed> $params
     */
    public function getStats(array $params = []): JobStats
    {
        $response = $this->httpClient->get('jobs/stats', $params);

        return JobStats::fromArray($response);
    }

    /**
     * Get status of multiple jobs at once.
     *
     * @param array<string> $jobIds
     */
    public function batchStatus(array $jobIds): BatchStatusResponse
    {
        if (count($jobIds) === 0) {
            return BatchStatusResponse::fromArray(['statuses' => []]);
        }

        if (count($jobIds) > 100) {
            throw new InvalidArgumentException('Maximum 100 job IDs allowed per request');
        }

        $response = $this->httpClient->get('jobs/status', [
            'ids' => implode(',', $jobIds),
        ]);

        return BatchStatusResponse::fromArray($response);
    }

    /**
     * Bulk enqueue multiple jobs (1 to 100, one queue).
     *
     * Batch params: `queue` (or `queueName`), `jobs`, and the optional
     * `defaultPriority`, `defaultMaxRetries` and `defaultTimeoutSeconds`. A plain
     * list of jobs that all name the same queue works too.
     *
     * Each job takes `payload`, `priority`, `idempotencyKey` and `scheduledAt` (or
     * `scheduledFor`), and also `maxRetries` and `timeoutSeconds`. The API knows
     * those two only for a whole batch, so jobs that differ in them are sent in
     * one request per combination; the result has the indexes of `$params`. All
     * requests are checked before the first one leaves. When a later one fails all
     * the same, the call returns: `$succeeded` lists the jobs that were created and
     * `$failed` the others, with `mayExist => true` where the answer was lost. Send
     * only those again that are listed in `$failed`, not the whole batch.
     *
     * @param array<string, mixed>|array<array<string, mixed>> $params Either BulkEnqueueParams or array of jobs
     */
    public function bulkEnqueue(array $params): BulkEnqueueResponse
    {
        // Support both formats: {queueName, jobs} or direct array of jobs
        if (isset($params['queueName']) || isset($params['queue']) || isset($params['jobs'])) {
            // Map 'queue' to 'queueName' (the API requires queue_name; the
            // documented `['queue' => ...]` form always failed validation).
            if (isset($params['queue']) && !isset($params['queueName'])) {
                $params['queueName'] = $params['queue'];
            }
            unset($params['queue']);
        } else {
            // Direct array of jobs: the API takes one queue for the whole batch,
            // so it can only be inferred when every job names the same queue.
            $queues = array_unique(array_map(
                static fn (mixed $job): string => is_array($job) ? (string) ($job['queueName'] ?? $job['queue'] ?? '') : '',
                $params,
            ));
            if (count($queues) !== 1 || $queues[array_key_first($queues)] === '') {
                throw new InvalidArgumentException(
                    'bulkEnqueue() needs a queue: pass [\'queueName\' => ..., \'jobs\' => [...]] '
                    . 'or a list of jobs that all name the same queueName.',
                );
            }
            $params = ['queueName' => (string) reset($queues), 'jobs' => $params];
        }

        if (!is_array($params['jobs'] ?? null)) {
            return BulkEnqueueResponse::fromArray($this->httpClient->post('jobs/bulk', $params));
        }

        return $this->postBulk($params, array_values($params['jobs']));
    }

    /**
     * @param array<string, mixed> $batch
     * @param list<mixed> $jobs
     */
    private function postBulk(array $batch, array $jobs): BulkEnqueueResponse
    {
        /** @var array<string, array{defaults: array<string, mixed>, jobs: array<int, mixed>}> $groups */
        $groups = [];
        foreach ($jobs as $index => $job) {
            $defaults = [];
            if (is_array($job)) {
                [$job, $defaults] = $this->bulkItem($job, $batch);
            }
            $key = serialize($defaults);
            $groups[$key]['defaults'] = $defaults;
            $groups[$key]['jobs'][$index] = $job;
        }

        if (count($groups) <= 1) {
            $group = array_values($groups)[0] ?? ['defaults' => [], 'jobs' => []];

            return BulkEnqueueResponse::fromArray($this->httpClient->post(
                'jobs/bulk',
                array_merge($batch, $group['defaults'], ['jobs' => array_values($group['jobs'])]),
            ));
        }

        $this->checkParts($batch, $jobs);
        $bodies = [];
        foreach ($groups as $key => $group) {
            $bodies[$key] = array_merge($batch, $group['defaults'], ['jobs' => array_values($group['jobs'])]);
            $this->httpClient->checkBody($bodies[$key]);
        }

        $results = ['succeeded' => [], 'failed' => []];
        $firstError = null;
        $stopped = false;
        foreach ($groups as $key => $group) {
            $indexes = array_keys($group['jobs']);

            try {
                $response = $stopped
                    ? self::allFailed($indexes, "Not sent, because an earlier part of the batch failed: {$firstError?->getMessage()}")
                    : $this->httpClient->post('jobs/bulk', $bodies[$key]);
            } catch (ValidationError|PayloadTooLargeError $e) {
                // About these jobs only. In one request the API would have created the others.
                $firstError ??= $e;
                $response = self::allFailed($indexes, $e->getMessage());
            } catch (SpooledError $e) {
                if ($results['succeeded'] === []) {
                    throw $e;
                }
                // Some jobs exist already. An exception would make the caller send
                // all of them again, so the result has to say what became of each.
                $stopped = true;
                $firstError = $e;
                $response = $this->httpClient->wasAnswerLost()
                    ? self::allFailed($indexes, "The answer was lost, the job may exist: {$e->getMessage()}", ['mayExist' => true])
                    : self::allFailed($indexes, $e->getMessage());
            }

            foreach (array_keys($results) as $kind) {
                foreach ($response[$kind] ?? [] as $entry) {
                    $entry['index'] = $indexes[(int) ($entry['index'] ?? 0)] ?? null;
                    $results[$kind][] = $entry;
                }
            }
        }

        if ($firstError !== null && $results['succeeded'] === []) {
            throw $firstError;
        }

        $byIndex = static fn (array $a, array $b): int => $a['index'] <=> $b['index'];
        usort($results['succeeded'], $byIndex);
        usort($results['failed'], $byIndex);

        return BulkEnqueueResponse::fromArray($results);
    }

    /**
     * An answer of the API in which every job failed.
     *
     * @param list<int> $indexes
     * @param array<string, mixed> $more
     * @return array{failed: list<array<string, mixed>>}
     */
    private static function allFailed(array $indexes, string $error, array $more = []): array
    {
        // "No job in the batch is valid; jobs[0]: <reason>; jobs[1]: <reason>": the
        // numbers count within this request, so each job gets its own reason.
        preg_match_all('~jobs\[(\d+)\]: (.*?)(?=; jobs\[\d+\]: |$)~s', $error, $matches);
        $reasons = array_combine($matches[1], $matches[2]);

        return ['failed' => array_map(
            static fn (int $position): array => ['index' => $position, 'error' => $reasons[$position] ?? $error] + $more,
            array_keys($indexes),
        )];
    }

    /**
     * Refuse a batch for which the API would refuse one of several requests: the
     * jobs of the others would exist by then.
     *
     * @param array<string, mixed> $batch
     * @param list<mixed> $jobs
     * @throws ValidationError as the API's answer to the whole batch would be
     */
    private function checkParts(array $batch, array $jobs): void
    {
        $refuse = static fn (string $field, string $message): never => throw new ValidationError(
            "{$field}: {$message}",
            'VALIDATION_ERROR',
            ['fields' => [$field => $message]],
            statusCode: 400,
        );

        if (count($jobs) > self::MAX_BATCH) {
            $refuse('jobs', 'Must provide 1-' . self::MAX_BATCH . ' jobs');
        }
        foreach (self::BATCH_DEFAULTS as $name => [$snake, $min, $max]) {
            $value = $batch['default' . ucfirst($name)] ?? $batch['default_' . $snake] ?? null;
            if ($value !== null && (!is_int($value) || $value < $min || $value > $max)) {
                $refuse('default' . ucfirst($name), "Must be a whole number from {$min} to {$max}");
            }
        }

        foreach ($jobs as $index => $job) {
            if (!is_array($job) || !array_key_exists('payload', $job)) {
                $refuse("jobs[{$index}].payload", 'Field `payload` is required');
            }
            if (!is_int($job['priority'] ?? 0)) {
                $refuse("jobs[{$index}].priority", 'Must be a whole number');
            }
            if (!is_string($job['idempotencyKey'] ?? $job['idempotency_key'] ?? '')) {
                $refuse("jobs[{$index}].idempotencyKey", 'Must be a string');
            }
            $at = $job['scheduledAt'] ?? $job['scheduled_at'] ?? $job['scheduledFor'] ?? $job['scheduled_for'] ?? null;
            if ($at !== null && !$at instanceof DateTimeInterface
                && !(is_string($at) && preg_match('~^\d{4}-\d\d-\d\d[T ]\d\d:\d\d.*(Z|[+-]\d\d(:?\d\d)?)$~i', $at) === 1)) {
                $refuse("jobs[{$index}].scheduledAt", 'Must be an RFC 3339 time or a DateTimeInterface');
            }
        }
    }

    /**
     * One job of a batch in the API's fields, and what it needs as a default of
     * its request.
     *
     * @param array<string, mixed> $job
     * @param array<string, mixed> $batch
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    private function bulkItem(array $job, array $batch): array
    {
        if (isset($job['scheduledFor']) && !isset($job['scheduledAt'])) {
            $job['scheduledAt'] = $job['scheduledFor'];
        }

        $defaults = [];
        foreach (self::BATCH_DEFAULTS as $name => [$snake, $min, $max]) {
            $value = $job[$name] ?? $job[$snake] ?? null;
            if ($value !== null) {
                $asked = $value;
                $value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max], 'flags' => FILTER_NULL_ON_FAILURE]);
                if ($value === null) {
                    // Such a value never reached the API, and the job was created.
                    $this->httpClient->warnIgnored('A job of jobs->bulkEnqueue()', [$name => $asked], [
                        $name => "It must be a whole number from {$min} to {$max}; the default of the batch applies.",
                    ]);
                }
            }
            $value ??= $batch['default' . ucfirst($name)] ?? $batch['default_' . $snake] ?? null;
            if ($value !== null) {
                $defaults['default' . ucfirst($name)] = $value;
            }
            unset($job[$name], $job[$snake]);
        }

        $queue = $job['queueName'] ?? $job['queue'] ?? $batch['queueName'] ?? null;
        unset($job['scheduledFor'], $job['queueName'], $job['queue']);
        $ownQueue = $queue !== ($batch['queueName'] ?? null) ? ['queueName' => $queue] : [];

        $create = 'Create this job with jobs->create().';
        $this->httpClient->warnIgnored('A job of jobs->bulkEnqueue()', $job + $ownQueue, [
            'queueName' => 'All jobs go to the queue of the batch: send one batch per queue.',
            'tags' => $create,
            'expiresAt' => $create,
            'parentJobId' => $create,
            'completionWebhook' => $create,
            'metadata' => 'A job has no metadata: put the values into payload.',
            'dependencies' => 'The job runs without waiting: use workflows->create().',
        ]);

        return [$job, $defaults];
    }

    // Worker processing endpoints

    /**
     * Claim jobs for worker processing.
     *
     * @param array<string, mixed> $params {queueName, workerId, limit?, leaseDurationSecs?}
     */
    public function claim(array $params): ClaimJobsResult
    {
        // Map 'queue' to 'queueName' for API compatibility
        if (isset($params['queue']) && !isset($params['queueName'])) {
            $params['queueName'] = $params['queue'];
            unset($params['queue']);
        }

        $response = $this->httpClient->post('jobs/claim', $params);

        return ClaimJobsResult::fromArray($response);
    }

    /**
     * Complete a job (worker ack).
     *
     * Retried on network errors, timeouts and 5xx (bounded by the client's
     * retry config), also while the circuit breaker is open: the call is fenced
     * by the lease, and a completion lost to a dropped connection would
     * otherwise re-run the job after its lease expires. If the answer of an
     * attempt was lost and the job turns out to be completed, that is a success.
     *
     * With `$once` the call is made once, without retries: `SpooledWorker` repeats
     * it itself, against the end of the lease.
     *
     * `leaseId` is required: pass the `leaseId` of the claimed job. The API
     * answers 422 (ValidationError) without it.
     *
     * @param array<string, mixed> $params {workerId, leaseId, result?}
     * @return array{success: bool}
     */
    public function complete(string $jobId, array $params, bool $once = false): array
    {
        if (isset($params['result'])) {
            $params['result'] = JsonText::withoutNul($params['result']);
        }

        try {
            return $this->settle($jobId, 'complete', $params, $once);
        } catch (ConflictError $e) {
            if ($this->httpClient->wasAnswerLost() && $this->wasSettledBefore($jobId, $e)) {
                return ['success' => true];
            }

            throw $e;
        }
    }

    /**
     * Fail a job (worker nack). Retried like {@see self::complete()}, or sent once with `$once`.
     *
     * The error text is made what the API stores: never empty, and cut at 4096
     * bytes without splitting a character.
     *
     * `leaseId` is required: pass the `leaseId` of the claimed job. The API
     * answers 422 (ValidationError) without it.
     *
     * @param array<string, mixed> $params {workerId, leaseId, error}
     * @return array{success: bool, error?: string}
     */
    public function fail(string $jobId, array $params, bool $once = false): array
    {
        $params['error'] = FailureText::coerce(isset($params['error']) ? (string) $params['error'] : null);

        try {
            return $this->settle($jobId, 'fail', $params, $once);
        } catch (ConflictError|NotFoundError $e) {
            if ($this->httpClient->wasAnswerLost() && $this->wasSettledBefore($jobId, $e, $params['error'])) {
                return ['success' => true];
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function settle(string $jobId, string $verb, array $params, bool $once): array
    {
        $path = 'jobs/' . PathSegment::id($jobId, 'job id') . "/{$verb}";

        return $once
            ? $this->httpClient->postOnce($path, $params)
            : $this->httpClient->post($path, $params, forceRetry: true);
    }

    /**
     * Give a claimed job back without running it: it can be claimed again at
     * once, and no retry is counted. For a worker that stops before it has begun
     * the job (API 0.1.134 or later; an older server answers 404,
     * `Spooled\Errors\NotFoundError`).
     *
     * `workerId` and `leaseId` are required. A lost lease, and a second release,
     * are a 409 (`Spooled\Errors\ConflictError`). The call is retried like
     * {@see self::complete()}, so it can end with that 409 although an earlier
     * attempt released the job.
     *
     * With `$timeout` (seconds) the call is made once, without retries, and
     * takes no longer than that.
     *
     * @param array<string, mixed> $params {workerId, leaseId}
     * @return array{success: bool}
     */
    public function release(string $jobId, array $params, ?float $timeout = null): array
    {
        $path = 'jobs/' . PathSegment::id($jobId, 'job id') . '/release';

        return $timeout === null
            ? $this->httpClient->post($path, $params, forceRetry: true)
            : $this->httpClient->postWithin($path, $params, $timeout);
    }

    /**
     * Extend job lease (heartbeat). Idempotent, so it is retried like {@see self::complete()}.
     *
     * `leaseId` is required: pass the `leaseId` of the claimed job. The API
     * answers 422 (ValidationError) without it.
     *
     * @param array<string, mixed> $params {workerId, leaseId, leaseDurationSecs?}
     * @return array{success: bool}
     */
    public function heartbeat(string $jobId, array $params): array
    {
        return $this->httpClient->post('jobs/' . PathSegment::id($jobId, 'job id') . '/heartbeat', $params, forceRetry: true);
    }

    /**
     * Whether a refused complete or fail had been recorded by an earlier attempt
     * whose answer was lost. Only asked after an attempt that may have reached the
     * API: after a 429 or a refused connection a 409 means that the lease is gone.
     *
     * A second complete is refused with "Job is already completed". A failed
     * job goes back to its queue without a worker and a lease, so a second fail
     * gets the answer of a lost lease: the stored error tells the two apart.
     *
     * @param string|null $failure The error text that was sent, null for a complete
     */
    private function wasSettledBefore(string $jobId, SpooledError $refusal, ?string $failure = null): bool
    {
        if ($refusal->isForeignAnswer()) {
            return false;
        }

        if ($failure === null) {
            return str_contains($refusal->getMessage(), 'already completed');
        }

        try {
            $stored = $this->get($jobId)->error;
        } catch (SpooledError) {
            return false;
        }

        return FailureText::isStoredAs($failure, $stored);
    }

    // Legacy DLQ methods for backward compatibility

    /**
     * @deprecated Use $this->dlq->list() instead
     * @param array<string, mixed> $params
     */
    public function dlqList(array $params = []): JobList
    {
        return $this->dlq->list($params);
    }

    /**
     * @deprecated Use $this->dlq->retry() instead
     * @param array<string, mixed> $params
     * @return array{retriedCount: int, retriedJobs: string[]}
     */
    public function dlqRetry(array $params): array
    {
        return $this->dlq->retry($params);
    }

    /**
     * @deprecated Use $this->dlq->purge() instead
     * @param array<string, mixed> $params
     * @return array{purgedCount: int}
     */
    public function dlqPurge(array $params): array
    {
        return $this->dlq->purge($params);
    }
}
