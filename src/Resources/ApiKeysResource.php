<?php

declare(strict_types=1);

namespace Spooled\Resources;

use Spooled\Errors\KeyRotationError;
use Spooled\Errors\SpooledError;
use Spooled\Types\ApiKey;
use Spooled\Types\ApiKeyList;
use Spooled\Types\SuccessResponse;
use Spooled\Util\ListQuery;
use Spooled\Util\PathSegment;

/**
 * API Keys resource for managing API keys.
 */
final class ApiKeysResource extends BaseResource
{
    /**
     * List API keys, newest first: a page of at most 100.
     *
     * `$result->hasMore` says whether another page follows (`offset`).
     *
     * @param array<string, mixed> $params {limit?, offset?}
     */
    public function list(array $params = []): ApiKeyList
    {
        $response = $this->httpClient->get('api-keys', $params);

        return ApiKeyList::fromArray(
            $response,
            isset($params['limit']) ? (int) $params['limit'] : null,
            ListQuery::hasMore($this->httpClient->getLastResponseHeader('X-Has-More')),
        );
    }

    /**
     * Create a new API key.
     *
     * @param array<string, mixed> $params
     */
    public function create(array $params): ApiKey
    {
        $response = $this->httpClient->post('api-keys', $params);

        return ApiKey::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Get an API key by ID.
     */
    public function get(string $keyId): ApiKey
    {
        $response = $this->httpClient->get('api-keys/' . PathSegment::id($keyId, 'API key id'));

        return ApiKey::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Update an API key.
     *
     * @param array<string, mixed> $params
     */
    public function update(string $keyId, array $params): ApiKey
    {
        $response = $this->httpClient->put('api-keys/' . PathSegment::id($keyId, 'API key id'), $params);

        return ApiKey::fromArray(self::requireOne($response, 'id'));
    }

    /**
     * Delete an API key.
     */
    public function delete(string $keyId): SuccessResponse
    {
        $response = $this->deleteRow('api-keys/' . PathSegment::id($keyId, 'API key id'));

        return SuccessResponse::fromArray($response);
    }

    /**
     * Revoke an API key (same as delete).
     */
    public function revoke(string $keyId): SuccessResponse
    {
        return $this->delete($keyId);
    }

    /**
     * Regenerate an API key.
     *
     * There is no POST /api-keys/{id}/regenerate. Create a replacement with
     * the same name/queues/rate limit/expiry, then delete the old row so the
     * raw key is shown once (create's `key` field).
     *
     * When the old key cannot be deleted, both are active and the new one is in
     * the error.
     *
     * @throws KeyRotationError when the new key exists but the old one could not be deleted
     */
    public function regenerate(string $keyId): ApiKey
    {
        $existing = $this->httpClient->get('api-keys/' . PathSegment::id($keyId, 'API key id'));
        $body = [
            'name' => (string) ($existing['name'] ?? ''),
        ];
        if (isset($existing['queues']) && is_array($existing['queues'])) {
            $body['queues'] = $existing['queues'];
        }
        $rateLimit = $existing['rateLimit'] ?? $existing['rate_limit'] ?? null;
        if ($rateLimit !== null) {
            $body['rateLimit'] = $rateLimit;
        }
        $expiresAt = $existing['expiresAt'] ?? $existing['expires_at'] ?? null;
        if (is_string($expiresAt) && $expiresAt !== '') {
            $body['expiresAt'] = $expiresAt;
        }

        $created = ApiKey::fromArray(self::requireOne($this->httpClient->post('api-keys', $body), 'id'));

        try {
            $this->deleteRow('api-keys/' . PathSegment::id($keyId, 'API key id'));
        } catch (SpooledError $e) {
            throw new KeyRotationError($created, $e);
        }

        return $created;
    }
}
