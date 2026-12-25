<?php

declare(strict_types=1);

namespace Spooled\Types;

use DateTimeImmutable;
use Exception;

/**
 * Represents a schedule.
 */
final readonly class Schedule
{
    public function __construct(
        public string $id,
        public string $name,
        public string $queue,
        public string $schedule,
        public bool $paused,
        /** Any JSON (backend payload_template is serde_json::Value). */
        public mixed $payload,
        public ?string $organizationId,
        public ?string $timezone,
        public int $priority,
        public int $maxRetries,
        public ?string $description,
        /** Any JSON, or null when the API omitted metadata. */
        public mixed $metadata,
        public ?string $lastRunAt,
        public ?string $nextRunAt,
        public int $runCount,
        public int $failedCount,
        public ?string $createdAt,
        public ?string $updatedAt,
        /** Job timeout in seconds (API `timeout_seconds`). */
        public int $timeoutSeconds = 300,
        /** Tags applied to jobs this schedule creates. Any JSON (`schedules.tags`). */
        public mixed $tags = null,
        /**
         * How the last run went: "running" (its job has not ended), "success", or
         * "failed" (the job was dead-lettered or cancelled, or the run could not
         * create one). Null for a schedule that never ran, and from a server
         * older than 0.1.135.
         */
        public ?string $lastRunStatus = null,
        /** @var list<string> Properties that hold a default, see wasSent() */
        private array $notSent = [],
    ) {
    }

    /**
     * Whether the API's answer had this property. False means that it holds a
     * default which says nothing about the schedule, as `$maxRetries` does on
     * the result of `create()` when the request did not set it: use `get()`.
     * Values that `create()` takes over from the request count as sent.
     *
     * Known for `payload`, `priority`, `maxRetries`, `timeoutSeconds`,
     * `runCount` and `failedCount`; true for every other property.
     */
    public function wasSent(string $property): bool
    {
        return !in_array($property, $this->notSent, true);
    }

    /**
     * Create from API response.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        // Handle is_active (backend) vs paused (SDK convention)
        // is_active=true means NOT paused, is_active=false means paused
        $isActive = $data['is_active'] ?? $data['isActive'] ?? null;
        $paused = isset($isActive) ? !$isActive : (bool) ($data['paused'] ?? false);

        $notSent = [];
        foreach ([
            'payload' => ['payload', 'payload_template', 'payloadTemplate'],
            'priority' => ['priority'],
            'maxRetries' => ['max_retries', 'maxRetries'],
            'timeoutSeconds' => ['timeout_seconds', 'timeoutSeconds'],
            'runCount' => ['run_count', 'runCount'],
            'failedCount' => ['failed_count', 'failedCount'],
        ] as $property => $keys) {
            if (array_intersect_key($data, array_flip($keys)) === []) {
                $notSent[] = $property;
            }
        }

        return new self(
            id: (string) ($data['id'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            queue: (string) ($data['queue'] ?? $data['queue_name'] ?? $data['queueName'] ?? ''),
            schedule: (string) ($data['schedule'] ?? $data['cron_expression'] ?? $data['cronExpression'] ?? ''),
            paused: $paused,
            payload: array_key_exists('payload', $data)
                ? $data['payload']
                : (array_key_exists('payload_template', $data)
                    ? $data['payload_template']
                    : (array_key_exists('payloadTemplate', $data)
                        ? $data['payloadTemplate']
                        : [])),
            organizationId: isset($data['organization_id']) ? (string) $data['organization_id']
                : (isset($data['organizationId']) ? (string) $data['organizationId'] : null),
            timezone: isset($data['timezone']) ? (string) $data['timezone'] : null,
            priority: (int) ($data['priority'] ?? 0),
            maxRetries: (int) ($data['max_retries'] ?? $data['maxRetries'] ?? 3),
            description: isset($data['description']) ? (string) $data['description'] : null,
            metadata: array_key_exists('metadata', $data) ? $data['metadata'] : null,
            lastRunAt: isset($data['last_run_at']) ? (string) $data['last_run_at']
                : (isset($data['lastRunAt']) ? (string) $data['lastRunAt'] : null),
            nextRunAt: isset($data['next_run_at']) ? (string) $data['next_run_at']
                : (isset($data['nextRunAt']) ? (string) $data['nextRunAt'] : null),
            runCount: (int) ($data['run_count'] ?? $data['runCount'] ?? 0),
            failedCount: (int) ($data['failed_count'] ?? $data['failedCount'] ?? 0),
            createdAt: isset($data['created_at']) ? (string) $data['created_at']
                : (isset($data['createdAt']) ? (string) $data['createdAt'] : null),
            updatedAt: isset($data['updated_at']) ? (string) $data['updated_at']
                : (isset($data['updatedAt']) ? (string) $data['updatedAt'] : null),
            timeoutSeconds: (int) ($data['timeout_seconds'] ?? $data['timeoutSeconds'] ?? 300),
            tags: array_key_exists('tags', $data) ? $data['tags'] : null,
            lastRunStatus: isset($data['last_run_status']) ? (string) $data['last_run_status']
                : (isset($data['lastRunStatus']) ? (string) $data['lastRunStatus'] : null),
            notSent: $notSent,
        );
    }
}

/**
 * Schedule list response.
 */
final readonly class ScheduleList
{
    /**
     * @param array<Schedule> $schedules
     */
    public function __construct(
        public array $schedules,
        public int $total,
        public int $page,
        public int $pageSize,
    ) {
    }

    /**
     * Create from API response.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        // Handle both wrapped and raw array responses.
        // Wrapped: { "schedules": [...], "total": 10, ... }
        // Raw: [ {...}, {...}, ... ] (the shape GET /api/v1/schedules returns)
        $isRawArray = isset($data[0]) && is_array($data[0]);
        $schedulesData = $isRawArray ? $data : ($data['schedules'] ?? $data['data'] ?? []);

        $schedules = array_map(
            fn (array $item) => Schedule::fromArray($item),
            $schedulesData,
        );

        return new self(
            schedules: $schedules,
            total: (int) ($data['total'] ?? count($schedules)),
            page: (int) ($data['page'] ?? 1),
            pageSize: (int) ($data['pageSize'] ?? $data['limit'] ?? count($schedules)),
        );
    }
}

/**
 * Schedule history entry.
 */
final readonly class ScheduleHistoryEntry
{
    public function __construct(
        public string $id,
        public string $scheduleId,
        public string $status,
        public ?string $jobId,
        public ?string $error,
        public ?string $executedAt,
        /** Seconds between `$executedAt` and `$completedAt`; null while the run is not finished. */
        public ?float $duration,
        /** `schedule_runs.completed_at`; null while a run is still pending. */
        public ?string $completedAt = null,
        /** Status of the job this run created; null without a job, or once it was removed. */
        public ?string $jobStatus = null,
    ) {
    }

    /**
     * Create from API response.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $startedAt = $data['executedAt'] ?? $data['startedAt'] ?? $data['started_at'] ?? null;
        $startedAt = $startedAt !== null ? (string) $startedAt : null;
        $completedAt = $data['completedAt'] ?? $data['completed_at'] ?? null;
        $completedAt = $completedAt !== null ? (string) $completedAt : null;

        return new self(
            id: (string) ($data['id'] ?? ''),
            scheduleId: (string) ($data['scheduleId'] ?? $data['schedule_id'] ?? ''),
            status: (string) ($data['status'] ?? ''),
            jobId: isset($data['jobId']) ? (string) $data['jobId']
                : (isset($data['job_id']) ? (string) $data['job_id'] : null),
            error: isset($data['errorMessage']) ? (string) $data['errorMessage']
                : (isset($data['error_message']) ? (string) $data['error_message']
                : (isset($data['error']) ? (string) $data['error'] : null)),
            executedAt: $startedAt,
            duration: isset($data['duration']) ? (float) $data['duration'] : self::secondsBetween($startedAt, $completedAt),
            completedAt: $completedAt,
            jobStatus: isset($data['jobStatus']) ? (string) $data['jobStatus'] : null,
        );
    }

    private static function secondsBetween(?string $start, ?string $end): ?float
    {
        if ($start === null || $end === null) {
            return null;
        }

        try {
            return max(0.0, (float) (new DateTimeImmutable($end))->format('U.u') - (float) (new DateTimeImmutable($start))->format('U.u'));
        } catch (Exception) {
            return null;
        }
    }
}
