<?php

declare(strict_types=1);

namespace Spooled\Resources;

use Spooled\Types\RetryDeliveryResponse;
use Spooled\Types\SuccessResponse;
use Spooled\Types\TestWebhookResponse;
use Spooled\Types\Webhook;
use Spooled\Types\WebhookDeliveryList;
use Spooled\Types\WebhookEvent;
use Spooled\Types\WebhookFormat;
use Spooled\Types\WebhookList;
use Spooled\Util\PathSegment;

/**
 * Webhooks resource for managing outgoing webhooks.
 */
final class WebhooksResource extends BaseResource
{
    /**
     * List all webhooks.
     *
     * The API has no filters or paging here: `$params` change nothing.
     *
     * @param array<string, mixed> $params
     */
    public function list(array $params = []): WebhookList
    {
        $response = $this->httpClient->get('outgoing-webhooks', $params);

        return WebhookList::fromArray($response);
    }

    /**
     * Create a new webhook.
     *
     * Params: `name`, `url`, `events` (event names as strings or
     * {@see WebhookEvent} cases: `job.created`, `job.started`,
     * `job.completed`, `job.failed`, `job.cancelled`, `job.deadlettered`,
     * `job.retried`, `queue.paused`, `queue.resumed`, `worker.registered`,
     * `worker.deregistered`, `schedule.triggered`, `workflow.completed`,
     * `workflow.failed`, `workflow.cancelled`), optional `secret`, `enabled`, and `format`
     * ({@see WebhookFormat}: `json` (default), `slack`, `discord` or `teams`).
     * An unknown event or format is a 400 (ValidationError).
     *
     * @param array{
     *     name?: string,
     *     url?: string,
     *     events?: array<string|WebhookEvent>,
     *     secret?: string,
     *     enabled?: bool,
     *     format?: string|WebhookFormat
     * }|array<string, mixed> $params
     */
    public function create(array $params): Webhook
    {
        $response = $this->httpClient->post('outgoing-webhooks', $params);

        return Webhook::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Get a webhook by ID.
     */
    public function get(string $webhookId): Webhook
    {
        $response = $this->httpClient->get('outgoing-webhooks/' . PathSegment::id($webhookId, 'webhook id'));

        return Webhook::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Update a webhook.
     *
     * The `secret` key is three-state, and passing it as null is destructive:
     *
     * - omit the key       - keep the current signing secret
     * - `'secret' => null` - CLEAR the secret; deliveries then go out unsigned,
     *                        with no `X-Spooled-Signature` header at all
     * - `'secret' => '..'` - replace the secret
     *
     * Build the params array from only the keys you mean to change. A params
     * array assembled from a form or config where an unset field becomes null
     * will silently disable HMAC signing, and a receiver that verifies
     * signatures will start rejecting every delivery.
     *
     * `events` and `format` take the same values as {@see self::create()}.
     *
     * @param array{
     *     name?: string,
     *     url?: string,
     *     events?: array<string|WebhookEvent>,
     *     secret?: string|null,
     *     enabled?: bool,
     *     format?: string|WebhookFormat
     * }|array<string, mixed> $params
     */
    public function update(string $webhookId, array $params): Webhook
    {
        $response = $this->httpClient->put('outgoing-webhooks/' . PathSegment::id($webhookId, 'webhook id'), $params);

        return Webhook::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Delete a webhook.
     */
    public function delete(string $webhookId): SuccessResponse
    {
        $response = $this->deleteRow('outgoing-webhooks/' . PathSegment::id($webhookId, 'webhook id'));

        return SuccessResponse::fromArray($response);
    }

    /**
     * Test a webhook.
     *
     * POST /outgoing-webhooks/{id}/test returns a probe result
     * (`success`, `status_code`, `response_time_ms`, `error`), not a delivery.
     */
    public function test(string $webhookId): TestWebhookResponse
    {
        $response = $this->httpClient->post('outgoing-webhooks/' . PathSegment::id($webhookId, 'webhook id') . '/test');

        return TestWebhookResponse::fromArray($response);
    }

    /**
     * Get webhook deliveries.
     *
     * Delivery history is retained, not permanent: rows are removed once they
     * pass the plan's history retention window (free 1 day, starter 7, pro 30,
     * enterprise 90), and only the newest 100 deliveries per webhook are
     * readable. Copy anything you need to keep into your own store. The API takes
     * no paging here: `$params` change nothing.
     *
     * @param array<string, mixed> $params
     */
    public function getDeliveries(string $webhookId, array $params = []): WebhookDeliveryList
    {
        $response = $this->httpClient->get('outgoing-webhooks/' . PathSegment::id($webhookId, 'webhook id') . '/deliveries', $params);

        return WebhookDeliveryList::fromArray($response);
    }

    /**
     * Retry a failed delivery.
     *
     * POST /outgoing-webhooks/{id}/retry/{delivery_id} returns success and
     * message, not a delivery row. A successful retry resets the webhook's
     * `failureCount` to 0. The delivery must still be within the plan's
     * history retention window; once the row is swept there is nothing left
     * to retry.
     */
    public function retryDelivery(string $webhookId, string $deliveryId): RetryDeliveryResponse
    {
        $response = $this->httpClient->post('outgoing-webhooks/' . PathSegment::id($webhookId, 'webhook id') . '/retry/' . PathSegment::id($deliveryId, 'delivery id'));

        return RetryDeliveryResponse::fromArray($response);
    }

    /**
     * Enable a webhook.
     *
     * This is also the recovery path for a webhook the platform disabled itself
     * after 20 consecutive failed deliveries (`lastStatus` of `auto_disabled`);
     * until it is enabled again it receives no events. Re-enabling is charged
     * against the plan webhook cap, so it can fail with HTTP 429 and error code
     * `QUOTA_EXCEEDED` (`Spooled\Errors\RateLimitError`).
     */
    public function enable(string $webhookId): Webhook
    {
        return $this->update($webhookId, ['enabled' => true]);
    }

    /**
     * Disable a webhook.
     *
     * Deliveries stop until the webhook is enabled again.
     */
    public function disable(string $webhookId): Webhook
    {
        return $this->update($webhookId, ['enabled' => false]);
    }
}
