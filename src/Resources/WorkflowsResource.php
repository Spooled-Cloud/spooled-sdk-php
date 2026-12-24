<?php

declare(strict_types=1);

namespace Spooled\Resources;

use Spooled\Http\HttpClient;
use Spooled\Types\SuccessResponse;
use Spooled\Types\Workflow;
use Spooled\Types\WorkflowList;
use Spooled\Util\PathSegment;

/**
 * Workflows resource for managing workflows.
 */
final class WorkflowsResource extends BaseResource
{
    /** Workflow jobs sub-resource */
    public readonly WorkflowJobsSubResource $jobs;

    public function __construct(HttpClient $httpClient)
    {
        parent::__construct($httpClient);
        $this->jobs = new WorkflowJobsSubResource($httpClient);
    }

    /**
     * List all workflows.
     *
     * @param array<string, mixed> $params
     */
    public function list(array $params = []): WorkflowList
    {
        $response = $this->httpClient->get('workflows', $params);

        return WorkflowList::fromArray($response);
    }

    /**
     * Create a new workflow.
     *
     * @param array<string, mixed> $params
     */
    public function create(array $params): Workflow
    {
        $params = $this->mapWriteParams($params);

        $response = $this->httpClient->post('workflows', $params);
        $response = $this->applyCreateFallbacks($response, $params);

        return Workflow::fromArray(self::requireOne($response, 'id', 'workflowId'));
    }

    /**
     * Get a workflow by ID.
     */
    public function get(string $workflowId): Workflow
    {
        $response = $this->httpClient->get('workflows/' . PathSegment::id($workflowId, 'workflow id'));

        return Workflow::fromArray(self::requireOne($response, 'id', 'workflowId'));
    }

    /**
     * Cancel a workflow.
     */
    public function cancel(string $workflowId): Workflow
    {
        $response = $this->httpClient->post('workflows/' . PathSegment::id($workflowId, 'workflow id') . '/cancel');

        return Workflow::fromArray(self::requireOne($response, 'id', 'workflowId'));
    }

    /**
     * Retry a failed workflow.
     *
     * Resets all failed/deadletter jobs back to pending and resumes the workflow.
     * Only workflows with status 'failed' can be retried.
     */
    public function retry(string $workflowId): Workflow
    {
        $response = $this->httpClient->post('workflows/' . PathSegment::id($workflowId, 'workflow id') . '/retry');

        return Workflow::fromArray(self::requireOne($response, 'id', 'workflowId'));
    }

    /**
     * Cancel a workflow. Nothing is deleted.
     *
     * There is no DELETE /workflows/{id}. POST cancel is the terminal action
     * (pending jobs are cancelled; the workflow row stays with status cancelled).
     */
    public function delete(string $workflowId): SuccessResponse
    {
        $this->httpClient->post('workflows/' . PathSegment::id($workflowId, 'workflow id') . '/cancel');

        return new SuccessResponse(true);
    }

    /**
     * Map documented job aliases onto the names POST /workflows expects.
     * The HTTP layer snake-cases camelCase keys (queueName -> queue_name).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function mapWriteParams(array $params): array
    {
        if (!isset($params['jobs']) || !is_array($params['jobs'])) {
            return $params;
        }

        foreach ($params['jobs'] as $i => $job) {
            if (!is_array($job)) {
                continue;
            }
            if (isset($job['queue']) && !isset($job['queueName']) && !isset($job['queue_name'])) {
                $job['queueName'] = $job['queue'];
                unset($job['queue']);
            }
            if (isset($job['name']) && !isset($job['key'])) {
                $job['key'] = $job['name'];
                unset($job['name']);
            }
            if (isset($job['dependencies']) && !isset($job['dependsOn']) && !isset($job['depends_on'])) {
                $job['dependsOn'] = $job['dependencies'];
                unset($job['dependencies']);
            }
            $params['jobs'][$i] = $job;
        }

        return $params;
    }

    /**
     * POST /workflows returns {workflowId, jobIds, status} and never echoes
     * name or totalJobs. Backfill from the request so create() matches get().
     *
     * @param array<string, mixed> $response
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function applyCreateFallbacks(array $response, array $params): array
    {
        foreach (['name', 'description', 'metadata'] as $key) {
            if (!array_key_exists($key, $response) && array_key_exists($key, $params)) {
                $response[$key] = $params[$key];
            }
        }

        if (!isset($response['totalJobs']) && !isset($response['total_jobs'])) {
            $jobIds = $response['jobIds'] ?? $response['job_ids'] ?? null;
            $jobs = $params['jobs'] ?? null;
            $response['totalJobs'] = is_array($jobIds)
                ? count($jobIds)
                : (is_array($jobs) ? count($jobs) : 0);
        }

        return $response;
    }
}
