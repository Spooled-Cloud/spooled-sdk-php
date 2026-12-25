<?php

declare(strict_types=1);

namespace Spooled\Grpc;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Spooled\Util\FailureText;
use Spooled\Util\JsonText;
use Spooled\Util\ListQuery;
use Spooled\Util\Timestamp;

/**
 * gRPC Queue operations resource.
 */
final class GrpcQueueResource
{
    public function __construct(
        private readonly SpooledGrpcClient $client,
    ) {
    }

    /**
     * Enqueue a job via gRPC.
     *
     * Params: `queueName` (or `queue`), `payload`, `priority`, `maxRetries`,
     * `timeoutSeconds`, `idempotencyKey`, `scheduledAt` (or `scheduledFor`) and
     * `tags` (a map; gRPC knows only text values).
     *
     * The payload travels as a `google.protobuf.Struct`, so it must be a JSON
     * object, and integers beyond 2^53 lose precision. Use REST
     * (`$client->jobs->create()`) for other payloads; REST keeps them exactly.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws InvalidArgumentException when the payload is not a JSON object
     */
    public function enqueue(array $params): array
    {
        $client = $this->client->getQueueClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\EnqueueRequest();
        $request->setQueueName((string) ($params['queueName'] ?? $params['queue'] ?? 'default'));

        $request->setPayload(self::struct($params['payload'] ?? [], 'payload'));

        if (isset($params['priority'])) {
            $request->setPriority((int) $params['priority']);
        }

        if (isset($params['maxRetries'])) {
            $request->setMaxRetries((int) $params['maxRetries']);
        }

        if (isset($params['timeoutSeconds'])) {
            $request->setTimeoutSeconds((int) $params['timeoutSeconds']);
        } elseif (isset($params['timeout_seconds'])) {
            $request->setTimeoutSeconds((int) $params['timeout_seconds']);
        }

        if (isset($params['idempotencyKey'])) {
            $request->setIdempotencyKey((string) $params['idempotencyKey']);
        }

        $scheduledAt = $params['scheduledAt'] ?? $params['scheduledFor'] ?? null;
        if ($scheduledAt !== null) {
            $timestamp = new \Google\Protobuf\Timestamp();
            $timestamp->setSeconds(Timestamp::toUnixSeconds($scheduledAt));
            $request->setScheduledAt($timestamp);
        }

        if (is_array($params['tags'] ?? null)) {
            $tags = [];
            foreach ($params['tags'] as $name => $value) {
                $tags[(string) $name] = is_string($value) ? $value : (string) json_encode($value);
            }
            $request->setTags($tags);
        }

        [$response, $status] = $client->Enqueue($request, $metadata, $this->client->getCallOptions())->wait();

        if ($status->code !== \Grpc\STATUS_OK) {
            throw new RuntimeException("gRPC error: {$status->details}", $status->code);
        }

        return [
            'jobId' => $response->getJobId(),
            'id' => $response->getJobId(),
            'created' => $response->getCreated(),
        ];
    }

    /**
     * Dequeue a job via gRPC.
     *
     * Params: `queueName` (or `queue`), `workerId`, `batchSize` and
     * `leaseDurationSecs` (omitted: the server's 300 s lease). Each returned job
     * carries the `leaseId` that complete/fail/renewLease must send back.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function dequeue(array $params): ?array
    {
        $client = $this->client->getQueueClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\DequeueRequest();
        $request->setQueueName((string) ($params['queueName'] ?? $params['queue'] ?? 'default'));

        if (isset($params['workerId'])) {
            $request->setWorkerId((string) $params['workerId']);
        }

        if (isset($params['leaseDurationSecs'])) {
            $request->setLeaseDurationSecs((int) $params['leaseDurationSecs']);
        }

        if (isset($params['batchSize'])) {
            $request->setBatchSize((int) $params['batchSize']);
        }

        [$response, $status] = $client->Dequeue($request, $metadata, $this->client->getCallOptions())->wait();

        if ($status->code !== \Grpc\STATUS_OK) {
            if ($status->code === \Grpc\STATUS_NOT_FOUND) {
                return null;
            }

            throw new RuntimeException("gRPC error: {$status->details}", $status->code);
        }

        $jobs = $response->getJobs();
        $result = ['jobs' => []];

        foreach ($jobs ?? [] as $job) {
            $result['jobs'][] = self::jobToArray($job);
        }

        return $result;
    }

    /**
     * Get job by ID via gRPC.
     *
     * @return array<string, mixed>
     */
    public function getJob(string $jobId): array
    {
        $client = $this->client->getQueueClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\GetJobRequest();
        $request->setJobId($jobId);

        [$response, $status] = $client->GetJob($request, $metadata, $this->client->getCallOptions())->wait();

        // Return null job for NOT_FOUND (matches Node.js SDK behavior)
        if ($status->code === \Grpc\STATUS_NOT_FOUND) {
            return ['job' => null];
        }

        if ($status->code !== \Grpc\STATUS_OK) {
            throw new RuntimeException("gRPC error: {$status->details}", $status->code);
        }

        $job = $response->getJob();
        if ($job === null) {
            return ['job' => null];
        }

        return ['job' => self::jobToArray($job)];
    }

    /**
     * Complete a job via gRPC.
     *
     * Params: `jobId`, `workerId`, `leaseId` (required by the server: the
     * `leaseId` the dequeue returned; without it the call is INVALID_ARGUMENT)
     * and `result`. `result` travels as a `google.protobuf.Struct`: a JSON
     * object only, and integers beyond 2^53 lose precision (REST keeps them).
     *
     * A lost or mismatched lease is {@see LeaseLostException} (a
     * RuntimeException with `errorCode` `LEASE_EXPIRED`). Other statuses stay
     * a plain `RuntimeException`.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws LeaseLostException when the lease expired or the lease id does not match
     */
    public function complete(array $params): array
    {
        $client = $this->client->getQueueClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\CompleteRequest();
        $request->setJobId((string) $params['jobId']);

        if (isset($params['workerId'])) {
            $request->setWorkerId((string) $params['workerId']);
        }

        if (isset($params['result'])) {
            $request->setResult(self::struct(JsonText::withoutNul($params['result']), 'result'));
        }

        // Lease fencing token from dequeue; when set, completion succeeds only
        // if it matches the job's current lease.
        if (isset($params['leaseId'])) {
            $request->setLeaseId((string) $params['leaseId']);
        }

        [$response, $status] = $client->Complete($request, $metadata, $this->client->getCallOptions())->wait();

        $this->throwUnlessOk($status);

        return [
            'success' => $response->getSuccess(),
        ];
    }

    /**
     * Fail a job via gRPC.
     *
     * Params: `jobId`, `workerId`, `leaseId` (required by the server: the
     * `leaseId` the dequeue returned; without it the call is INVALID_ARGUMENT),
     * `error`, and `retry`. `retry` omitted or true retries the job according to
     * its `max_retries`; `retry => false` moves it to the dead-letter queue now.
     *
     * A lost or mismatched lease is {@see LeaseLostException}, same as
     * {@see complete()}.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws LeaseLostException when the lease expired or the lease id does not match
     */
    public function fail(array $params): array
    {
        $client = $this->client->getQueueClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\FailRequest();
        $request->setJobId((string) $params['jobId']);
        $request->setError(FailureText::coerce(isset($params['error']) ? (string) $params['error'] : 'Unknown error'));

        if (isset($params['workerId'])) {
            $request->setWorkerId((string) $params['workerId']);
        }

        // `retry` is `optional bool` (field 4): true or omitted retries per the
        // job's max_retries, false dead-letters the job now. Always sent, so a
        // server from before the field had presence (where omitted meant false)
        // still retries by default. Only an explicit false dead-letters.
        $request->setRetry(!isset($params['retry']) || (bool) $params['retry']);

        // Lease fencing token from dequeue; when set, the failure succeeds only
        // if it matches the job's current lease.
        if (isset($params['leaseId'])) {
            $request->setLeaseId((string) $params['leaseId']);
        }

        [$response, $status] = $client->Fail($request, $metadata, $this->client->getCallOptions())->wait();

        $this->throwUnlessOk($status);

        return [
            'willRetry' => $response->getWillRetry(),
            'nextRetryDelaySecs' => $response->getNextRetryDelaySecs(),
        ];
    }

    /**
     * Get queue statistics via gRPC.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getStats(array $params): array
    {
        $client = $this->client->getQueueClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\GetQueueStatsRequest();
        $request->setQueueName((string) ($params['queueName'] ?? $params['queue'] ?? 'default'));

        [$response, $status] = $client->GetQueueStats($request, $metadata, $this->client->getCallOptions())->wait();

        if ($status->code !== \Grpc\STATUS_OK) {
            throw new RuntimeException("gRPC error: {$status->details}", $status->code);
        }

        return [
            'queueName' => $response->getQueueName(),
            'pending' => $response->getPending(),
            'scheduled' => $response->getScheduled(),
            'processing' => $response->getProcessing(),
            'completed' => $response->getCompleted(),
            'failed' => $response->getFailed(),
            'deadLettered' => $response->getDeadletter(),
            'total' => $response->getTotal(),
            // Age of the oldest pending job.
            'maxAgeMs' => $response->getMaxAgeMs(),
        ];
    }

    /**
     * Renew job lease via gRPC.
     *
     * Params: `jobId`, `workerId`, `leaseId` (the `leaseId` the dequeue
     * returned) and `extensionSecs`.
     *
     * A lost or mismatched lease is {@see LeaseLostException}, same as
     * {@see complete()}. The REST worker
     * stops the running handler on that error and does not settle the job.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws LeaseLostException when the lease expired or the lease id does not match
     */
    public function renewLease(array $params): array
    {
        $client = $this->client->getQueueClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\RenewLeaseRequest();
        $request->setJobId((string) $params['jobId']);
        $request->setWorkerId((string) $params['workerId']);

        if (isset($params['extensionSecs'])) {
            $request->setExtensionSecs((int) $params['extensionSecs']);
        }

        // Lease fencing token from dequeue; when set, the renewal succeeds only
        // if it matches the job's current lease.
        if (isset($params['leaseId'])) {
            $request->setLeaseId((string) $params['leaseId']);
        }

        [$response, $status] = $client->RenewLease($request, $metadata, $this->client->getCallOptions())->wait();

        $this->throwUnlessOk($status);

        return [
            'success' => $response->getSuccess(),
            'newExpiresAt' => $response->getNewExpiresAt()?->getSeconds(),
        ];
    }

    /**
     * Give a dequeued job back without running it: it can be claimed again at
     * once, and no retry is counted. For a worker that stops before it has begun
     * the job.
     *
     * Params: `jobId`, `workerId` and `leaseId` (the `leaseId` the dequeue
     * returned). A lost lease, and a second release, are a
     * {@see LeaseLostException}. A server older than 0.1.134 answers
     * UNIMPLEMENTED, a RuntimeException with that code.
     *
     * @param array<string, mixed> $params
     * @return array{success: bool}
     * @throws LeaseLostException when the lease expired or the lease id does not match
     */
    public function release(array $params): array
    {
        $client = $this->client->getQueueClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\ReleaseRequest();
        $request->setJobId((string) $params['jobId']);
        $request->setWorkerId((string) $params['workerId']);

        if (isset($params['leaseId'])) {
            $request->setLeaseId((string) $params['leaseId']);
        }

        [$response, $status] = $client->Release($request, $metadata, $this->client->getCallOptions())->wait();

        $this->throwUnlessOk($status);

        return [
            'success' => $response->getSuccess(),
        ];
    }

    /**
     * Unary Complete, Fail, RenewLease and Release report a lost lease as
     * FAILED_PRECONDITION with the message only ("Lease expired", or the REST
     * lease-mismatch text). Those become {@see LeaseLostException}, a
     * RuntimeException subclass, so a caller can tell a lost lease apart while
     * existing `catch (RuntimeException)` handlers keep working. Any other
     * status, including a FAILED_PRECONDITION that is not a lease loss
     * ("Job is already completed"), stays a plain RuntimeException.
     *
     * @param object $status gRPC status (`code`, `details`)
     */
    private function throwUnlessOk(object $status): void
    {
        if ($status->code === \Grpc\STATUS_OK) {
            return;
        }

        $details = isset($status->details) && is_string($status->details) ? $status->details : '';
        if ($status->code === \Grpc\STATUS_FAILED_PRECONDITION && self::isLeaseLossDetail($details)) {
            throw new LeaseLostException('gRPC error: ' . ($details !== '' ? $details : 'Lease expired'), (int) $status->code);
        }

        throw new RuntimeException('gRPC error: ' . $details, (int) $status->code);
    }

    /**
     * Messages the server puts on FAILED_PRECONDITION when this worker no
     * longer holds the job. Kept in lockstep with the unary classifier in the
     * backend (`processing_lease_miss` / `LEASE_MISMATCH_MESSAGE`).
     */
    private static function isLeaseLossDetail(string $details): bool
    {
        return $details === 'Lease expired'
            || $details === "lease_id does not match the job's current lease; this worker no longer holds it";
    }

    /**
     * A JSON object as a `google.protobuf.Struct`, the only JSON gRPC carries.
     */
    private static function struct(mixed $value, string $what): \Google\Protobuf\Struct
    {
        try {
            $json = $value === [] ? '{}' : json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("The {$what} cannot be JSON-encoded: {$e->getMessage()}", 0, $e);
        }
        if (!str_starts_with($json, '{')) {
            throw new InvalidArgumentException(
                "gRPC can only carry a JSON object as the {$what} (an array with string keys). Use REST for a list or a scalar.",
            );
        }

        $struct = new \Google\Protobuf\Struct();
        $struct->mergeFromJsonString($json);

        return $struct;
    }

    /**
     * @return array<string, mixed>
     */
    private static function jobToArray(\Spooled\V1\Job $job): array
    {
        $json = static fn (?\Google\Protobuf\Struct $struct): mixed => $struct !== null
            ? json_decode($struct->serializeToJsonString(), true)
            : null;
        $time = static fn (?\Google\Protobuf\Timestamp $at): ?string => $at !== null
            ? ListQuery::rfc3339($at->toDateTime())
            : null;
        $text = static fn (string $value): ?string => $value !== '' ? $value : null;

        return [
            'id' => $job->getId(),
            'jobId' => $job->getId(),
            'organizationId' => $text($job->getOrganizationId()),
            'queueName' => $job->getQueueName(),
            'payload' => $json($job->getPayload()) ?? [],
            'result' => $json($job->getResult()),
            // A number, see \Spooled\V1\JobStatus.
            'status' => $job->getStatus(),
            'priority' => $job->getPriority(),
            'retryCount' => $job->getRetryCount(),
            'maxRetries' => $job->getMaxRetries(),
            'timeoutSeconds' => $job->getTimeoutSeconds(),
            'lastError' => $text($job->getLastError()),
            'idempotencyKey' => $text($job->getIdempotencyKey()),
            'assignedWorkerId' => $text($job->getAssignedWorkerId()),
            'createdAt' => $time($job->getCreatedAt()),
            'scheduledAt' => $time($job->getScheduledAt()),
            'startedAt' => $time($job->getStartedAt()),
            'completedAt' => $time($job->getCompletedAt()),
            'leaseExpiresAt' => $time($job->getLeaseExpiresAt()),
            // Lease fencing token; echo back on complete/fail/renewLease
            'leaseId' => $text($job->getLeaseId()),
        ];
    }
}
