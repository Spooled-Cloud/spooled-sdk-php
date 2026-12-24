<?php

declare(strict_types=1);

namespace Spooled\Resources;

use Spooled\Errors\NotFoundError;
use Spooled\Types\JobWithDependencies;
use Spooled\Types\WorkflowJob;
use Spooled\Types\WorkflowJobStatus;
use Spooled\Util\PathSegment;

/**
 * Sub-resource for workflow jobs operations.
 */
final class WorkflowJobsSubResource extends BaseResource
{
    /**
     * List all jobs in a workflow.
     *
     * @param array<string, mixed> $params
     * @return array<WorkflowJob>
     */
    public function list(string $workflowId, array $params = []): array
    {
        $response = $this->httpClient->get('workflows/' . PathSegment::id($workflowId, 'workflow id'));

        return $this->jobsFromDetail($response);
    }

    /**
     * Get a specific job within a workflow.
     */
    public function get(string $workflowId, string $jobId): WorkflowJob
    {
        foreach ($this->list($workflowId) as $job) {
            if ($job->id === $jobId) {
                return $job;
            }
        }

        throw new NotFoundError("Job {$jobId} not found in workflow {$workflowId}");
    }

    /**
     * Get the status of all jobs in a workflow.
     *
     * @return array<WorkflowJobStatus>
     */
    public function getStatus(string $workflowId): array
    {
        $statuses = [];
        foreach ($this->list($workflowId) as $job) {
            $statuses[] = new WorkflowJobStatus(
                jobId: $job->id,
                key: $job->key,
                status: $job->status,
                retryCount: $job->retryCount,
                error: $job->error,
            );
        }

        return $statuses;
    }

    /**
     * Get job dependencies.
     *
     * Note: This queries the jobs endpoint, not workflows endpoint.
     */
    public function getDependencies(string $jobId): JobWithDependencies
    {
        $response = $this->httpClient->get('jobs/' . PathSegment::id($jobId, 'job id') . '/dependencies');

        return JobWithDependencies::fromArray($response);
    }

    /**
     * Add dependencies to a job.
     *
     * @param array<string, mixed> $params {dependsOnJobIds?: string[], dependsOn?: string[], dependencyMode?: string}
     * @return array{success: bool, added: int, dependenciesMet: bool, dependencies: mixed}
     */
    public function addDependencies(string $jobId, array $params): array
    {
        $ids = $params['dependsOn'] ?? $params['dependsOnJobIds'] ?? $params['depends_on'] ?? [];
        $mode = $params['dependencyMode'] ?? $params['dependency_mode'] ?? null;
        $type = $params['dependencyType'] ?? $params['dependency_type'] ?? null;
        if ($mode === null && ($type === 'all' || $type === 'any')) {
            $mode = $type;
        }

        $body = ['dependsOn' => $ids];
        if ($mode !== null) {
            $body['dependencyMode'] = $mode;
        }

        $response = $this->httpClient->post('jobs/' . PathSegment::id($jobId, 'job id') . '/dependencies', $body);
        $added = (int) ($response['dependenciesAdded'] ?? $response['added'] ?? 0);

        return [
            'success' => $added > 0,
            'added' => $added,
            'dependenciesMet' => (bool) ($response['dependenciesMet'] ?? false),
            'dependencies' => $response['dependencies'] ?? [],
        ];
    }

    /**
     * @param array<string, mixed> $detail
     * @return array<WorkflowJob>
     */
    private function jobsFromDetail(array $detail): array
    {
        $jobs = $detail['jobs'] ?? [];
        if (!is_array($jobs) || $jobs === [] || isset($jobs['id'])) {
            return [];
        }

        $deps = is_array($detail['dependencies'] ?? null) ? $detail['dependencies'] : [];
        $workflowId = (string) ($detail['id'] ?? '');
        $mapped = [];

        foreach ($jobs as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (string) ($item['id'] ?? '');
            $dependsOn = [];
            foreach ($deps as $edge) {
                if (is_array($edge) && (string) ($edge['childJobId'] ?? '') === $id) {
                    $dependsOn[] = (string) ($edge['parentJobId'] ?? '');
                }
            }
            $item['dependsOn'] = $dependsOn;
            $item['workflowId'] ??= $workflowId;
            if (isset($item['error']) && is_array($item['error'])) {
                $item['error'] = (string) ($item['error']['message'] ?? '');
            }
            if (isset($item['attempt']) && !isset($item['retryCount'])) {
                $item['retryCount'] = $item['attempt'];
            }
            $mapped[] = WorkflowJob::fromArray($item);
        }

        return $mapped;
    }
}
