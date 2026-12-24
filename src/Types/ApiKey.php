<?php

declare(strict_types=1);

namespace Spooled\Types;

/**
 * Represents an API key.
 */
final readonly class ApiKey
{
    public function __construct(
        public string $id,
        public string $name,
        public string $prefix,
        public ?string $key,
        public bool $active,
        public ?string $organizationId,
        /** @var array<string>|null */
        public ?array $scopes,
        public ?string $expiresAt,
        /**
         * Coarse: the API writes this at most once per key per five minutes, not
         * once per request, so it can be up to five minutes behind. It answers
         * "has this key been used lately", not "did that request just happen" -
         * do not use it to confirm an individual call, and give key-rotation
         * tooling a margin wider than the write interval before treating a key
         * as unused.
         */
        public ?string $lastUsedAt,
        public ?string $createdAt,
        /** @deprecated The API does not send it; always null. */
        public ?string $updatedAt,
        /** The key's own limit in requests per minute; null for none. */
        public ?int $rateLimit = null,
    ) {
    }

    /**
     * Create from API response.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            prefix: (string) ($data['prefix'] ?? $data['keyPrefix'] ?? $data['key_prefix'] ?? ''),
            key: isset($data['key']) ? (string) $data['key'] : null,
            active: (bool) ($data['active'] ?? $data['isActive'] ?? $data['is_active'] ?? true),
            organizationId: isset($data['organizationId']) ? (string) $data['organizationId'] : null,
            // List/get send `queues` (empty = all). `scopes` is not an API field.
            scopes: self::stringList($data['queues'] ?? $data['scopes'] ?? null),
            expiresAt: isset($data['expiresAt']) ? (string) $data['expiresAt'] : null,
            lastUsedAt: isset($data['lastUsedAt']) ? (string) $data['lastUsedAt']
                : (isset($data['lastUsed']) ? (string) $data['lastUsed']
                : (isset($data['last_used']) ? (string) $data['last_used'] : null)),
            createdAt: isset($data['createdAt']) ? (string) $data['createdAt'] : null,
            updatedAt: isset($data['updatedAt']) ? (string) $data['updatedAt'] : null,
            rateLimit: isset($data['rateLimit']) ? (int) $data['rateLimit'] : null,
        );
    }

    /**
     * @return array<string>|null
     */
    private static function stringList(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }
}

/**
 * API key list response.
 */
final readonly class ApiKeyList
{
    /**
     * @param array<ApiKey> $apiKeys
     */
    public function __construct(
        public array $apiKeys,
        /** Number of keys on this page; the API sends no total. */
        public int $total,
        /** Whether another page follows (the API's `X-Has-More` header). */
        public bool $hasMore = false,
    ) {
    }

    /**
     * Create from API response.
     *
     * @param array<string, mixed> $data
     * @param int|null $requestedLimit The `limit` the request sent, if any
     * @param bool|null $hasMoreHeader The `X-Has-More` header, when the response carried it
     */
    public static function fromArray(array $data, ?int $requestedLimit = null, ?bool $hasMoreHeader = null): self
    {
        // Handle both wrapped and raw array responses.
        // Wrapped: { "apiKeys": [...], "total": 10 }
        // Raw: [ {...}, {...}, ... ] (the shape GET /api/v1/api-keys returns)
        $isRawArray = isset($data[0]) && is_array($data[0]);
        $apiKeysData = $isRawArray ? $data : ($data['apiKeys'] ?? $data['keys'] ?? $data['data'] ?? []);

        $apiKeys = array_map(
            fn (array $item) => ApiKey::fromArray($item),
            $apiKeysData,
        );

        return new self(
            apiKeys: $apiKeys,
            total: (int) ($data['total'] ?? count($apiKeys)),
            // An older server sends no header: a full page may not be the last.
            hasMore: $hasMoreHeader ?? count($apiKeys) >= max(1, min(100, $requestedLimit ?? 100)),
        );
    }
}
