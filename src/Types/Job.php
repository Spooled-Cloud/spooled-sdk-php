<?php

declare(strict_types=1);

namespace Spooled\Types;

/**
 * Job status enumeration.
 */
enum JobStatus: string
{
    case PENDING = 'pending';
    case SCHEDULED = 'scheduled';
    case PROCESSING = 'processing';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case DEADLETTER = 'deadletter';
    case CANCELLED = 'cancelled';
    /** REST never sends this; claim responses use status processing. */
    case CLAIMED = 'claimed';
}

/**
 * Represents a job in the queue.
 */
final readonly class Job
{
    public function __construct(
        public string $id,
        public string $queueName,
        public string $status,
        /** Any JSON. A list has no payloads: `[]` there says nothing, use get(). */
        public mixed $payload,
        public int $priority,
        public int $retryCount,
        public int $maxRetries,
        public ?string $workerId,
        /** @deprecated The API sends no worker name on a job; always null. Use `$workerId`. */
        public ?string $workerName,
        /**
         * @deprecated The API sends no schedule id on a job, including a job a
         *             schedule created; always null.
         */
        public ?string $scheduleId,
        public ?string $workflowId,
        public ?string $parentJobId,
        public ?string $organizationId,
        public ?string $error,
        /** Any JSON, or null when the API omitted result. */
        public mixed $result,
        /** Any JSON, or null when the API omitted tags. */
        public mixed $tags,
        /** @deprecated A job has no metadata; always null. */
        public mixed $metadata,
        public ?string $idempotencyKey,
        public ?string $createdAt,
        public ?string $updatedAt,
        public ?string $scheduledFor,
        public ?string $startedAt,
        public ?string $completedAt,
        public ?string $claimedAt,
        public ?string $leaseExpiresAt,
        public ?string $expiresAt,
        /** Fencing token for the current lease; echo on complete/fail/heartbeat */
        public ?string $leaseId = null,
        /** From list `job_type` or GET `payload.job_type`. */
        public ?string $jobType = null,
        /** Job timeout in seconds (API `timeout_seconds`; required on GET). */
        public int $timeoutSeconds = 300,
        /** @var list<string> Properties that hold a default, see wasSent() */
        private array $notSent = [],
    ) {
    }

    /**
     * Whether the API's answer had this property. False means that it holds a
     * default which says nothing about the job, as `$payload` (`[]`) does on a
     * job from a list: use `get()`.
     *
     * Known for `payload`, `priority`, `retryCount`, `maxRetries` and
     * `timeoutSeconds`; true for every other property.
     */
    public function wasSent(string $property): bool
    {
        return !in_array($property, $this->notSent, true);
    }

    /**
     * Create from API response array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $notSent = [];
        foreach ([
            'payload' => ['payload'],
            'priority' => ['priority'],
            'retryCount' => ['retryCount', 'retry_count', 'attempt'],
            'maxRetries' => ['maxRetries', 'max_retries'],
            'timeoutSeconds' => ['timeoutSeconds', 'timeout_seconds'],
        ] as $property => $keys) {
            if (array_intersect_key($data, array_flip($keys)) === []) {
                $notSent[] = $property;
            }
        }

        return new self(
            id: (string) ($data['id'] ?? ''),
            queueName: (string) ($data['queueName'] ?? $data['queue'] ?? ''),
            status: (string) ($data['status'] ?? 'pending'),
            payload: array_key_exists('payload', $data) ? $data['payload'] : [],
            priority: (int) ($data['priority'] ?? 0),
            retryCount: (int) ($data['retryCount'] ?? $data['retry_count'] ?? $data['attempt'] ?? 0),
            maxRetries: (int) ($data['maxRetries'] ?? $data['max_retries'] ?? 3),
            workerId: isset($data['workerId']) ? (string) $data['workerId']
                : (isset($data['assignedWorkerId']) ? (string) $data['assignedWorkerId']
                : (isset($data['assigned_worker_id']) ? (string) $data['assigned_worker_id'] : null)),
            workerName: isset($data['workerName']) ? (string) $data['workerName'] : null,
            scheduleId: isset($data['scheduleId']) ? (string) $data['scheduleId'] : null,
            workflowId: isset($data['workflowId']) ? (string) $data['workflowId'] : null,
            parentJobId: isset($data['parentJobId']) ? (string) $data['parentJobId'] : null,
            organizationId: isset($data['organizationId']) ? (string) $data['organizationId'] : null,
            error: isset($data['error']) ? (string) $data['error']
                : (isset($data['lastError']) ? (string) $data['lastError']
                : (isset($data['last_error']) ? (string) $data['last_error'] : null)),
            result: array_key_exists('result', $data) ? $data['result'] : null,
            tags: array_key_exists('tags', $data) ? $data['tags'] : null,
            metadata: array_key_exists('metadata', $data) ? $data['metadata'] : null,
            idempotencyKey: isset($data['idempotencyKey']) ? (string) $data['idempotencyKey'] : null,
            createdAt: isset($data['createdAt']) ? (string) $data['createdAt'] : null,
            updatedAt: isset($data['updatedAt']) ? (string) $data['updatedAt'] : null,
            scheduledFor: isset($data['scheduledFor']) ? (string) $data['scheduledFor']
                : (isset($data['scheduledAt']) ? (string) $data['scheduledAt'] : null),
            startedAt: isset($data['startedAt']) ? (string) $data['startedAt'] : null,
            completedAt: isset($data['completedAt']) ? (string) $data['completedAt'] : null,
            claimedAt: isset($data['claimedAt']) ? (string) $data['claimedAt'] : null,
            leaseExpiresAt: isset($data['leaseExpiresAt']) ? (string) $data['leaseExpiresAt'] : null,
            expiresAt: isset($data['expiresAt']) ? (string) $data['expiresAt'] : null,
            leaseId: isset($data['leaseId']) ? (string) $data['leaseId']
                : (isset($data['lease_id']) ? (string) $data['lease_id'] : null),
            jobType: self::jobTypeFrom($data),
            timeoutSeconds: (int) ($data['timeoutSeconds'] ?? $data['timeout_seconds'] ?? 300),
            notSent: $notSent,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function jobTypeFrom(array $data): ?string
    {
        foreach (['jobType', 'job_type'] as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && $data[$key] !== '') {
                return $data[$key];
            }
        }
        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        foreach (['jobType', 'job_type'] as $key) {
            if (isset($payload[$key]) && is_string($payload[$key]) && $payload[$key] !== '') {
                return $payload[$key];
            }
        }

        return null;
    }

    /**
     * Convert to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'queueName' => $this->queueName,
            'status' => $this->status,
            'payload' => $this->payload,
            'priority' => $this->priority,
            'retryCount' => $this->retryCount,
            'maxRetries' => $this->maxRetries,
            'workerId' => $this->workerId,
            'workerName' => $this->workerName,
            'scheduleId' => $this->scheduleId,
            'workflowId' => $this->workflowId,
            'parentJobId' => $this->parentJobId,
            'organizationId' => $this->organizationId,
            'error' => $this->error,
            'result' => $this->result,
            'tags' => $this->tags,
            'metadata' => $this->metadata,
            'idempotencyKey' => $this->idempotencyKey,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'scheduledFor' => $this->scheduledFor,
            'startedAt' => $this->startedAt,
            'completedAt' => $this->completedAt,
            'claimedAt' => $this->claimedAt,
            'leaseExpiresAt' => $this->leaseExpiresAt,
            'leaseId' => $this->leaseId,
            'jobType' => $this->jobType,
            'timeoutSeconds' => $this->timeoutSeconds,
        ], fn ($v) => $v !== null);
    }
}

/**
 * Parameters for creating a job.
 */
final readonly class CreateJobParams
{
    public string $queue;

    /** Any JSON (backend payload is serde_json::Value). */
    public mixed $payload;

    public int $priority;

    public int $maxRetries;

    public ?string $scheduledFor;

    /** Any JSON, or null when omitted. */
    public mixed $tags;

    /** @deprecated Has no effect: a job has no metadata. Put the values into the payload or tags. */
    public mixed $metadata;

    public ?string $idempotencyKey;

    /**
     * @deprecated Has no effect: the job runs without waiting. Use `parentJobId` or workflows.
     * @var array<string>|null
     */
    public ?array $dependencies;

    /** Job timeout in seconds (API `timeoutSeconds`). */
    public int $timeoutSeconds;

    private bool $hasMaxRetries;

    private bool $hasTimeoutSeconds;

    /**
     * @param array<string>|null $dependencies
     */
    public function __construct(
        string $queue,
        mixed $payload,
        int $priority = 0,
        ?int $maxRetries = null,
        ?string $scheduledFor = null,
        mixed $tags = null,
        mixed $metadata = null,
        ?string $idempotencyKey = null,
        ?array $dependencies = null,
        ?int $timeoutSeconds = null,
    ) {
        $this->queue = $queue;
        $this->payload = $payload;
        $this->priority = $priority;
        $this->maxRetries = $maxRetries ?? 3;
        $this->scheduledFor = $scheduledFor;
        $this->tags = $tags;
        $this->metadata = $metadata;
        $this->idempotencyKey = $idempotencyKey;
        $this->dependencies = $dependencies;
        $this->timeoutSeconds = $timeoutSeconds ?? 300;
        $this->hasMaxRetries = $maxRetries !== null;
        $this->hasTimeoutSeconds = $timeoutSeconds !== null;
    }

    /**
     * Convert to array for API request.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'queue' => $this->queue,
            'payload' => $this->payload,
            'priority' => $this->priority,
            // API expects scheduledAt; scheduledFor is the SDK alias.
            'scheduledAt' => $this->scheduledFor,
            'tags' => $this->tags,
            'metadata' => $this->metadata,
            'idempotencyKey' => $this->idempotencyKey,
            'dependencies' => $this->dependencies,
        ];

        if ($this->hasMaxRetries) {
            $data['maxRetries'] = $this->maxRetries;
        }
        if ($this->hasTimeoutSeconds) {
            $data['timeoutSeconds'] = $this->timeoutSeconds;
        }

        return array_filter($data, fn ($v) => $v !== null);
    }
}

/**
 * POST /jobs returns {id, created}, not a full Job.
 */
final readonly class CreateJobResult
{
    public function __construct(
        public string $id,
        public bool $created,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            created: array_key_exists('created', $data) ? (bool) $data['created'] : true,
        );
    }
}

/**
 * Job list response.
 */
final readonly class JobList
{
    /** Page size the API applies when a list request names no `limit`. */
    public const DEFAULT_PAGE_SIZE = 50;

    /** Largest page the API returns; a bigger `limit` is clamped to this. */
    public const MAX_PAGE_SIZE = 100;

    /**
     * @param array<Job> $jobs
     */
    public function __construct(
        public array $jobs,
        /** Number of jobs on this page; the API sends no total. Counts are in `jobs->getStats()`. */
        public int $total,
        public int $page,
        public int $pageSize,
        public bool $hasMore,
    ) {
    }

    /**
     * Create from API response.
     *
     * `GET /jobs` and `GET /jobs/dlq` return a bare array and say in the
     * `X-Has-More` response header whether another page follows. That header
     * decides `hasMore` when it is given. Without it (an older server) a full
     * page can only be told from the last one by comparing the row count with
     * the page size that was requested, which reports one extra page when the
     * last page happens to be exactly full.
     *
     * @param array<string, mixed> $data
     * @param int|null $requestedLimit The `limit` the list request sent, if any
     * @param bool|null $hasMoreHeader The `X-Has-More` header, when the response carried it
     */
    public static function fromArray(array $data, ?int $requestedLimit = null, ?bool $hasMoreHeader = null): self
    {
        // Handle both wrapped and raw array responses
        // Wrapped: { "jobs": [...], "total": 10, ... }
        // Raw: [ {...}, {...}, ... ]
        $isRawArray = isset($data[0]) && is_array($data[0]);
        $jobsData = $isRawArray ? $data : ($data['jobs'] ?? $data['data'] ?? []);

        $jobs = array_map(
            fn (array $item) => Job::fromArray($item),
            $jobsData,
        );

        // The API clamps the page to 1..100, so a `limit` of 500 still returns 100 rows.
        $pageSize = isset($data['pageSize']) || isset($data['limit'])
            ? (int) ($data['pageSize'] ?? $data['limit'])
            : max(1, min(self::MAX_PAGE_SIZE, $requestedLimit ?? self::DEFAULT_PAGE_SIZE));

        return new self(
            jobs: $jobs,
            total: (int) ($data['total'] ?? $data['totalJobs'] ?? count($jobs)),
            page: (int) ($data['page'] ?? 1),
            pageSize: $pageSize,
            hasMore: $hasMoreHeader
                ?? (bool) ($data['hasMore'] ?? (count($jobs) > 0 && count($jobs) >= max(1, $pageSize))),
        );
    }
}

/**
 * Job statistics.
 */
final readonly class JobStats
{
    public function __construct(
        public int $pending,
        public int $claimed,
        public int $completed,
        public int $failed,
        public int $cancelled,
        public int $scheduled,
        public int $deadletter,
        public int $processing,
        public int $total,
    ) {
    }

    /**
     * Create from API response.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            pending: (int) ($data['pending'] ?? 0),
            claimed: (int) ($data['claimed'] ?? $data['processing'] ?? 0),
            completed: (int) ($data['completed'] ?? 0),
            failed: (int) ($data['failed'] ?? 0),
            cancelled: (int) ($data['cancelled'] ?? 0),
            scheduled: (int) ($data['scheduled'] ?? 0),
            deadletter: (int) ($data['deadletter'] ?? 0),
            processing: (int) ($data['processing'] ?? $data['claimed'] ?? 0),
            total: (int) ($data['total'] ?? 0),
        );
    }
}

/**
 * Claimed job for worker processing.
 */
final readonly class ClaimedJob
{
    public function __construct(
        public string $id,
        public string $queueName,
        /** Any JSON (backend payload is serde_json::Value). */
        public mixed $payload,
        public int $retryCount,
        public int $maxRetries,
        public int $timeoutSeconds,
        public ?string $leaseExpiresAt = null,
        /**
         * Fencing token for the current lease. Returned by claim/dequeue;
         * echo it back on complete/fail/heartbeat so the operation applies
         * only to the lease this worker actually holds (null = legacy).
         */
        public ?string $leaseId = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            queueName: (string) ($data['queueName'] ?? $data['queue'] ?? ''),
            payload: array_key_exists('payload', $data) ? $data['payload'] : [],
            retryCount: (int) ($data['retryCount'] ?? $data['retry_count'] ?? 0),
            maxRetries: (int) ($data['maxRetries'] ?? $data['max_retries'] ?? 3),
            timeoutSeconds: (int) ($data['timeoutSeconds'] ?? $data['timeout_seconds'] ?? 300),
            leaseExpiresAt: isset($data['leaseExpiresAt']) ? (string) $data['leaseExpiresAt'] : null,
            leaseId: isset($data['leaseId']) ? (string) $data['leaseId']
                : (isset($data['lease_id']) ? (string) $data['lease_id'] : null),
        );
    }
}

/**
 * Result of claiming jobs.
 */
final readonly class ClaimJobsResult
{
    /**
     * @param array<ClaimedJob> $jobs
     */
    public function __construct(
        public array $jobs,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $jobs = array_map(
            fn (array $item) => ClaimedJob::fromArray($item),
            $data['jobs'] ?? [],
        );

        return new self(jobs: $jobs);
    }
}

/**
 * Batch job status.
 */
final readonly class BatchJobStatus
{
    public function __construct(
        public string $id,
        public string $status,
        public string $queueName,
        public int $retryCount,
        public string $createdAt,
        public ?string $completedAt = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            status: (string) ($data['status'] ?? ''),
            queueName: (string) ($data['queueName'] ?? $data['queue'] ?? ''),
            retryCount: (int) ($data['retryCount'] ?? $data['retry_count'] ?? 0),
            createdAt: (string) ($data['createdAt'] ?? ''),
            completedAt: isset($data['completedAt']) ? (string) $data['completedAt'] : null,
        );
    }
}

/**
 * Batch status response.
 */
final readonly class BatchStatusResponse
{
    /**
     * @param array<BatchJobStatus> $statuses
     */
    public function __construct(
        public array $statuses,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        // API might return array directly or wrapped in 'statuses'
        $items = $data['statuses'] ?? $data;
        if (!is_array($items) || (isset($items[0]) && !is_array($items[0]))) {
            $items = [];
        }

        $statuses = array_map(
            fn (array $item) => BatchJobStatus::fromArray($item),
            $items,
        );

        return new self(statuses: $statuses);
    }
}

/**
 * Bulk enqueue response.
 */
final readonly class BulkEnqueueResponse
{
    /**
     * @param array<array{index: int, jobId: string, created: bool}> $succeeded
     * @param array<array{index: int, error: string, mayExist?: bool}> $failed `mayExist`: the answer was lost,
     *                                                                         so this job may have been created
     */
    public function __construct(
        public array $succeeded,
        public array $failed,
        public int $total,
        public int $successCount,
        public int $failureCount,
        /** Alias for successCount */
        public int $created,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $succeeded = $data['succeeded'] ?? [];
        $failed = $data['failed'] ?? [];
        $successCount = (int) ($data['successCount'] ?? $data['success_count'] ?? count($succeeded));

        return new self(
            succeeded: $succeeded,
            failed: $failed,
            total: (int) ($data['total'] ?? $successCount + count($failed)),
            successCount: $successCount,
            failureCount: (int) ($data['failureCount'] ?? $data['failure_count'] ?? count($failed)),
            created: $successCount,
        );
    }
}

/**
 * Generic success response.
 */
final readonly class SuccessResponse
{
    public function __construct(
        public bool $success,
        public ?string $message = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            success: (bool) ($data['success'] ?? true),
            message: isset($data['message']) ? (string) $data['message'] : null,
        );
    }
}
