<?php

declare(strict_types=1);

namespace Spooled\Resources;

use Spooled\Http\HttpClient;
use Spooled\Types\JobList;
use Spooled\Util\ListQuery;

/**
 * DLQ (Dead Letter Queue) operations interface.
 */
final class DlqOperations
{
    public function __construct(private readonly HttpClient $httpClient)
    {
    }

    /**
     * List jobs in dead-letter queue.
     *
     * Takes the same filters as {@see JobsResource::list()} except `status`.
     * `hasMore` comes from the API's `X-Has-More` header.
     *
     * @param array<string, mixed> $params
     */
    public function list(array $params = []): JobList
    {
        $params = ListQuery::normalize(self::mapQueueAlias($params));
        $response = $this->httpClient->get('jobs/dlq', $params);

        return JobList::fromArray(
            $response,
            self::requestedLimit($params),
            ListQuery::hasMore($this->httpClient->getLastResponseHeader('X-Has-More')),
        );
    }

    /**
     * Retry jobs from DLQ.
     *
     * @param array<string, mixed> $params
     * @return array{retriedCount: int, retriedJobs: string[]}
     */
    public function retry(array $params): array
    {
        return $this->httpClient->post('jobs/dlq/retry', self::mapQueueAlias($params));
    }

    /**
     * Purge jobs from DLQ.
     *
     * @param array<string, mixed> $params Must include 'confirm' => true
     * @return array{purgedCount: int}
     */
    public function purge(array $params): array
    {
        return $this->httpClient->post('jobs/dlq/purge', self::mapQueueAlias($params));
    }

    /**
     * Map the documented `queue` alias to the API's `queueName`.
     *
     * The DLQ retry and purge bodies accept only `queue_name` and ignore
     * unknown keys, so an unmapped `queue` silently widened the operation to
     * EVERY queue of the organization (a purge deleted dead-lettered jobs
     * everywhere). `create`/`list`/`claim` already map it; these did not.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function mapQueueAlias(array $params): array
    {
        if (isset($params['queue']) && !isset($params['queueName'])) {
            $params['queueName'] = $params['queue'];
        }
        unset($params['queue']);

        return $params;
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function requestedLimit(array $params): ?int
    {
        return isset($params['limit']) ? (int) $params['limit'] : null;
    }
}
