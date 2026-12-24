<?php

declare(strict_types=1);

namespace Spooled\Grpc;

use RuntimeException;

/**
 * gRPC Workers operations resource.
 */
final class GrpcWorkersResource
{
    public function __construct(
        private readonly SpooledGrpcClient $client,
    ) {
    }

    /**
     * Register a worker via gRPC.
     *
     * Params: `queueName` (or `queue`), `hostname`, `workerType`, `version`,
     * `concurrency` (or `maxConcurrency`), `metadata` (string map) and the
     * optional stable `workerId` (1-128 characters of letters, digits, `-`,
     * `_`, `.`). Registering again with the same `workerId` updates that worker
     * instead of adding one; an id another organization uses is ALREADY_EXISTS.
     * Worker ids are global across all organizations, so a fixed name or a bare
     * hostname may already be taken: omit `workerId` to get a generated one.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function register(array $params): array
    {
        $client = $this->client->getWorkerClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\RegisterWorkerRequest();
        $request->setQueueName((string) ($params['queueName'] ?? $params['queue'] ?? 'default'));
        $request->setHostname((string) ($params['hostname'] ?? gethostname()));
        $request->setWorkerType((string) ($params['workerType'] ?? $params['worker_type'] ?? 'php'));
        $request->setVersion((string) ($params['version'] ?? \Spooled\Version::VERSION));

        // Stable worker id (optional, 1-128 chars of letters, digits, `-`, `_`,
        // `.`): registering again with the same id updates that worker instead
        // of adding one, so a restart does not count twice against the plan's
        // worker limit. Omitted or empty: the server assigns a new id.
        $workerId = $params['workerId'] ?? $params['worker_id'] ?? null;
        if ($workerId !== null && (string) $workerId !== '') {
            $request->setWorkerId((string) $workerId);
        }

        // `maxConcurrency` (the REST name) is accepted next to `concurrency`.
        $concurrency = $params['concurrency'] ?? $params['maxConcurrency'] ?? null;
        if ($concurrency !== null) {
            $request->setMaxConcurrency((int) $concurrency);
        }

        if (isset($params['metadata']) && is_array($params['metadata'])) {
            // metadata is a map<string, string> in protobuf
            $metadataArray = [];
            foreach ($params['metadata'] as $key => $value) {
                $metadataArray[(string) $key] = (string) $value;
            }
            $request->setMetadata($metadataArray);
        }

        [$response, $status] = $client->Register($request, $metadata, $this->client->getCallOptions())->wait();

        if ($status->code !== \Grpc\STATUS_OK) {
            throw new RuntimeException("gRPC error: {$status->details}", $status->code);
        }

        return [
            'workerId' => $response->getWorkerId(),
            'leaseDurationSecs' => $response->getLeaseDurationSecs(),
            'heartbeatIntervalSecs' => $response->getHeartbeatIntervalSecs(),
        ];
    }

    /**
     * Send worker heartbeat via gRPC.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function heartbeat(array $params): array
    {
        $client = $this->client->getWorkerClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\HeartbeatRequest();
        $request->setWorkerId((string) $params['workerId']);

        if (isset($params['currentJobs'])) {
            $request->setCurrentJobs((int) $params['currentJobs']);
        }

        if (isset($params['status'])) {
            $request->setStatus((string) $params['status']);
        }

        [$response, $status] = $client->Heartbeat($request, $metadata, $this->client->getCallOptions())->wait();

        if ($status->code !== \Grpc\STATUS_OK) {
            throw new RuntimeException("gRPC error: {$status->details}", $status->code);
        }

        return [
            'acknowledged' => $response->getAcknowledged(),
            'shouldDrain' => $response->getShouldDrain(),
        ];
    }

    /**
     * Deregister a worker via gRPC.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function deregister(array $params): array
    {
        $client = $this->client->getWorkerClient();
        $metadata = $this->client->getMetadata();

        $request = new \Spooled\V1\DeregisterRequest();
        $request->setWorkerId((string) $params['workerId']);

        [$response, $status] = $client->Deregister($request, $metadata, $this->client->getCallOptions())->wait();

        if ($status->code !== \Grpc\STATUS_OK) {
            throw new RuntimeException("gRPC error: {$status->details}", $status->code);
        }

        return [
            'success' => $response->getSuccess(),
        ];
    }
}
