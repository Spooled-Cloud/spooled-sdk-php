<?php

declare(strict_types=1);

namespace Spooled\Resources;

use Spooled\Errors\UnsupportedOperationError;
use Spooled\Http\HttpClient;
use Spooled\Types\ApiKey;
use Spooled\Types\CreateOrganizationResponse;
use Spooled\Types\Job;
use Spooled\Types\JobList;
use Spooled\Types\Organization;
use Spooled\Types\OrganizationList;
use Spooled\Types\QueueList;
use Spooled\Types\ScheduleList;
use Spooled\Types\SuccessResponse;
use Spooled\Types\Worker;
use Spooled\Types\WorkerList;
use Spooled\Types\WorkflowList;
use Spooled\Util\Casing;
use Spooled\Util\ListQuery;
use Spooled\Util\PathSegment;

/**
 * Admin resource for administrative operations.
 */
final class AdminResource extends BaseResource
{
    private ?string $adminKey;

    public function __construct(HttpClient $httpClient, ?string $adminKey = null)
    {
        parent::__construct($httpClient);
        $this->adminKey = $adminKey;
    }

    /**
     * List all organizations (admin).
     *
     * @param array<string, mixed> $params
     */
    public function listOrganizations(array $params = []): OrganizationList
    {
        $response = $this->httpClient->get('admin/organizations', $params, $this->getAdminHeaders());

        return OrganizationList::fromArray($response);
    }

    /**
     * Create an organization (admin), whatever the registration mode.
     *
     * The initial API key is only shown once; save `$result->apiKey->key`.
     *
     * @param array<string, mixed> $params {name, slug, billingEmail?, planTier?}
     */
    public function createOrganization(array $params): CreateOrganizationResponse
    {
        $response = $this->httpClient->post('admin/organizations', $params, [], $this->getAdminHeaders());

        return CreateOrganizationResponse::fromArray($response);
    }

    /**
     * Get an organization (admin).
     */
    public function getOrganization(string $orgId): Organization
    {
        $response = $this->httpClient->get('admin/organizations/' . PathSegment::id($orgId, 'organization id'), [], $this->getAdminHeaders());

        return Organization::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Update an organization (admin).
     *
     * Params: `planTier`, `billingEmail`, `settings`, `customLimits` (see
     * {@see self::setOrganizationLimits()}), `stripeCustomerId` and
     * `stripeSubscriptionId`. The name cannot be changed here.
     *
     * @param array<string, mixed> $params
     */
    public function updateOrganization(string $orgId, array $params): Organization
    {
        if (is_array($params['customLimits'] ?? null)) {
            $params['customLimits'] = self::limitNames($params['customLimits']);
        }
        $response = $this->httpClient->patch('admin/organizations/' . PathSegment::id($orgId, 'organization id'), $params, [], $this->getAdminHeaders());

        return Organization::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Delete an organization (admin).
     *
     * Soft-delete by default. `$hardDelete` sends `?hard_delete=true`, which
     * permanently removes the org and its data. `?hard=true` is ignored.
     */
    public function deleteOrganization(string $orgId, bool $hardDelete = false): SuccessResponse
    {
        $query = $hardDelete ? ['hard_delete' => 'true'] : [];
        $response = $this->deleteRow(
            'admin/organizations/' . PathSegment::id($orgId, 'organization id'),
            $query,
            $this->getAdminHeaders(),
        );

        return SuccessResponse::fromArray($response);
    }

    /**
     * Create an API key for an organization (admin).
     *
     * The key is only shown once; save `$apiKey->key`.
     *
     * @param array<string, mixed> $params {name, queues?, expiresAt?, rateLimit?} (servers up to 0.1.131 ignore the last two)
     */
    public function createApiKey(string $orgId, array $params): ApiKey
    {
        $response = $this->httpClient->post(
            'admin/organizations/' . PathSegment::id($orgId, 'organization id') . '/api-keys',
            $params,
            [],
            $this->getAdminHeaders(),
        );

        return ApiKey::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Reset the usage counters of an organization (admin).
     */
    public function resetUsage(string $orgId): SuccessResponse
    {
        $response = $this->httpClient->post(
            'admin/organizations/' . PathSegment::id($orgId, 'organization id') . '/reset-usage',
            null,
            [],
            $this->getAdminHeaders(),
        );

        return SuccessResponse::fromArray($response);
    }

    /**
     * The plan tiers with their limits (admin).
     *
     * @return array<array<string, mixed>>
     */
    public function listPlans(): array
    {
        return $this->httpClient->get('admin/plans', [], $this->getAdminHeaders());
    }

    /**
     * List jobs.
     *
     * Takes the filters of {@see JobsResource::list()}. As with the other job,
     * queue, worker, schedule and workflow methods here, the admin key does not
     * reach other organizations: they act on the organization of the client's
     * own API key.
     *
     * There is no `GET /admin/jobs`. The backend contract is `GET /jobs`.
     *
     * @param array<string, mixed> $params
     */
    public function listJobs(array $params = []): JobList
    {
        $params = ListQuery::jobFilters($params);
        $response = $this->httpClient->get('jobs', $params, $this->getAdminHeaders());

        return JobList::fromArray(
            $response,
            isset($params['limit']) ? (int) $params['limit'] : null,
            ListQuery::hasMore($this->httpClient->getLastResponseHeader('X-Has-More')),
        );
    }

    /**
     * Get a job by ID.
     *
     * There is no `GET /admin/jobs/{id}`. The backend contract is `GET /jobs/{id}`.
     */
    public function getJob(string $jobId): Job
    {
        $response = $this->httpClient->get('jobs/' . PathSegment::id($jobId, 'job id'), [], $this->getAdminHeaders());

        return Job::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Cancel a pending or scheduled job.
     *
     * There is no `POST /admin/jobs/{id}/cancel`. The backend contract is
     * `DELETE /jobs/{id}`, which returns 204. Parsing that empty body as a Job
     * produced id="" and status="pending", so we fetch the cancelled row.
     */
    public function cancelJob(string $jobId): Job
    {
        return $this->cancelAndFetch($jobId, $this->getAdminHeaders());
    }

    /**
     * List workers.
     *
     * There is no `GET /admin/workers`. The backend contract is `GET /workers`.
     *
     * @param array<string, mixed> $params
     */
    public function listWorkers(array $params = []): WorkerList
    {
        $response = $this->httpClient->get('workers', $params, $this->getAdminHeaders());

        return WorkerList::fromArray($response);
    }

    /**
     * Get a worker by ID.
     *
     * There is no `GET /admin/workers/{id}`. The backend contract is `GET /workers/{id}`.
     */
    public function getWorker(string $workerId): Worker
    {
        $response = $this->httpClient->get('workers/' . PathSegment::id($workerId, 'worker id'), [], $this->getAdminHeaders());

        return Worker::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Deregister a worker.
     *
     * There is no `DELETE /admin/workers/{id}`. The backend contract is
     * `POST /workers/{id}/deregister` (DELETE on that path 405s).
     */
    public function deregisterWorker(string $workerId): SuccessResponse
    {
        $response = $this->httpClient->post(
            'workers/' . PathSegment::id($workerId, 'worker id') . '/deregister',
            null,
            [],
            $this->getAdminHeaders(),
        );

        return SuccessResponse::fromArray($response);
    }

    /**
     * List queues.
     *
     * There is no `GET /admin/queues`. The backend contract is `GET /queues`.
     *
     * @param array<string, mixed> $params
     */
    public function listQueues(array $params = []): QueueList
    {
        $response = $this->httpClient->get('queues', $params, $this->getAdminHeaders());

        return QueueList::fromArray($response);
    }

    /**
     * List schedules.
     *
     * There is no `GET /admin/schedules`. The backend contract is `GET /schedules`.
     *
     * @param array<string, mixed> $params
     */
    public function listSchedules(array $params = []): ScheduleList
    {
        $response = $this->httpClient->get('schedules', $params, $this->getAdminHeaders());

        return ScheduleList::fromArray($response);
    }

    /**
     * List workflows.
     *
     * There is no `GET /admin/workflows`. The backend contract is `GET /workflows`.
     *
     * @param array<string, mixed> $params
     */
    public function listWorkflows(array $params = []): WorkflowList
    {
        $response = $this->httpClient->get('workflows', $params, $this->getAdminHeaders());

        return WorkflowList::fromArray($response);
    }

    /**
     * Get system statistics (admin).
     *
     * @return array<string, mixed>
     */
    public function getStats(): array
    {
        return $this->httpClient->get('admin/stats', [], $this->getAdminHeaders());
    }

    /**
     * Get system configuration (admin).
     *
     * There is no `GET /admin/config`; the admin routes are organizations,
     * stats and plans.
     *
     * @deprecated Not supported by the Spooled API.
     * @return array<string, mixed>
     * @throws UnsupportedOperationError always, without a network call
     */
    public function getConfig(): array
    {
        throw new UnsupportedOperationError('AdminResource::getConfig', 'the API has no admin/config route');
    }

    /**
     * Update system configuration (admin).
     *
     * There is no `PUT /admin/config`.
     *
     * @deprecated Not supported by the Spooled API.
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     * @throws UnsupportedOperationError always, without a network call
     */
    public function updateConfig(array $config): array
    {
        unset($config);

        throw new UnsupportedOperationError('AdminResource::updateConfig', 'the API has no admin/config route');
    }

    /**
     * Delete a queue and all of its jobs.
     *
     * There is no `POST /admin/queues/{name}/purge`. The backend contract is
     * `DELETE /queues/{name}?delete_jobs=true`.
     */
    public function purgeQueue(string $queueName): SuccessResponse
    {
        $response = $this->deleteRow(
            'queues/' . PathSegment::name($queueName, 'queue name'),
            ['delete_jobs' => 'true'],
            $this->getAdminHeaders(),
        );

        return SuccessResponse::fromArray($response);
    }

    /**
     * Run maintenance tasks (admin).
     *
     * There is no `POST /admin/maintenance`; maintenance runs on the server's scheduler.
     *
     * @deprecated Not supported by the Spooled API.
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws UnsupportedOperationError always, without a network call
     */
    public function runMaintenance(array $params = []): array
    {
        unset($params);

        throw new UnsupportedOperationError(
            'AdminResource::runMaintenance',
            'the API has no admin/maintenance route; maintenance runs on the server scheduler',
        );
    }

    /**
     * Set organization limits (admin).
     *
     * There is no `PUT /admin/organizations/{id}/limits`. Custom limits are
     * `PATCH /admin/organizations/{id}` with `custom_limits`.
     *
     * The given limits replace all custom limits; an empty array resets the
     * organization to the limits of its plan.
     *
     * @param array<string, mixed> $limits e.g. `['maxActiveJobs' => 5000]` (or `max_active_jobs`)
     */
    public function setOrganizationLimits(string $orgId, array $limits): Organization
    {
        $response = $this->httpClient->patch(
            'admin/organizations/' . PathSegment::id($orgId, 'organization id'),
            ['customLimits' => self::limitNames($limits)],
            [],
            $this->getAdminHeaders(),
        );

        return Organization::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Get admin headers with admin key.
     *
     * @return array<string, string>
     */
    private function getAdminHeaders(): array
    {
        $headers = [];

        if ($this->adminKey !== null && $this->adminKey !== '') {
            $headers['X-Admin-Key'] = $this->adminKey;
        }

        return $headers;
    }

    /**
     * `custom_limits` is opaque JSON for the HTTP layer, but the API refuses
     * names it does not know, camelCase ones included.
     *
     * @param array<array-key, mixed> $limits
     * @return array<array-key, mixed>
     */
    private static function limitNames(array $limits): array
    {
        $named = [];
        foreach ($limits as $name => $value) {
            $named[is_string($name) ? Casing::toSnakeCase($name) : $name] = $value;
        }

        return $named;
    }
}
