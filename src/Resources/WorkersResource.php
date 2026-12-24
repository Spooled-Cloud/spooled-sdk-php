<?php

declare(strict_types=1);

namespace Spooled\Resources;

use Spooled\Types\Worker;
use Spooled\Types\WorkerList;
use Spooled\Util\PathSegment;

/**
 * Workers resource for managing workers.
 */
final class WorkersResource extends BaseResource
{
    /**
     * List workers.
     *
     * The API returns the 100 seen last and has no filters or paging: `$params`
     * change nothing.
     *
     * @param array<string, mixed> $params
     */
    public function list(array $params = []): WorkerList
    {
        $response = $this->httpClient->get('workers', $params);

        return WorkerList::fromArray($response);
    }

    /**
     * Register a new worker.
     *
     * Accepted keys: `queueName`, `hostname`, `maxConcurrency`, `workerType`,
     * `version`, `metadata`, and the optional `workerId`.
     *
     * `workerId` is 1-128 characters from `[A-Za-z0-9._-]`. Worker ids are
     * global across all Spooled organizations, so it must be unique to you: a
     * fixed name or a bare hostname may already be taken (HTTP 409). Supplying
     * a stable value unique to you (a prefix, the hostname and a random suffix
     * generated once; never a PID or a fresh UUID) makes registration an upsert, so a restarting worker reuses the row it already
     * owns; re-registering an id you own is not charged against the plan worker
     * cap. Omit it and the server mints a UUID instead, which means every
     * restart leaves the previous row holding a worker-cap slot until the
     * stale-worker reaper clears it about two minutes later - enough for a
     * crash-looping worker on a tight plan to quota itself out of registering.
     * An id owned by a different organization is rejected with HTTP 409
     * (`Spooled\Errors\ConflictError`).
     *
     * @param array<string, mixed> $params
     * @return Worker Worker with heartbeatIntervalSecs field
     */
    public function register(array $params): Worker
    {
        $response = self::requireOne($this->httpClient->post('workers/register', $params), 'id');

        // The answer has only the id, the queue and the two intervals. The rest is
        // what was sent; without it the worker had no hostname and no capacity.
        foreach (['hostname', 'maxConcurrency', 'workerType', 'version', 'metadata'] as $key) {
            if (!isset($response[$key]) && isset($params[$key])) {
                $response[$key] = $params[$key];
            }
        }

        return Worker::fromArray($response);
    }

    /**
     * Get a worker by ID.
     */
    public function get(string $workerId): Worker
    {
        $response = $this->httpClient->get('workers/' . PathSegment::id($workerId, 'worker id'));

        return Worker::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Send heartbeat for a worker.
     *
     * Backend returns an empty 200 body; there is no worker payload to decode.
     * Idempotent, so network errors, timeouts and 5xx are retried (a missed
     * heartbeat for 2 minutes gets the worker marked offline and its jobs released).
     *
     * @param array<string, mixed> $params `currentJobs` (0 when omitted), `status`, `metadata`
     */
    public function heartbeat(string $workerId, array $params = []): void
    {
        // Required by the API: a call without it was refused.
        if (!isset($params['currentJobs']) && !isset($params['current_jobs'])) {
            $params['currentJobs'] = 0;
        }

        $this->httpClient->post('workers/' . PathSegment::id($workerId, 'worker id') . '/heartbeat', $params, forceRetry: true);
    }

    /**
     * Deregister a worker.
     */
    public function deregister(string $workerId): void
    {
        $this->httpClient->post('workers/' . PathSegment::id($workerId, 'worker id') . '/deregister');
    }
}
