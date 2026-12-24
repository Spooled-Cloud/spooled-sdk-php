<?php

declare(strict_types=1);

namespace Spooled\Errors;

use Spooled\Types\ApiKey;

/**
 * `apiKeys->regenerate()` made a new key but could not delete the old one.
 *
 * Both keys are active. Take the new key from {@see self::getNewKey()} (the API
 * never shows it again) and delete the old one yourself. The key is not part of
 * the message, the details or a dump of this object, because errors end up in logs.
 */
final class KeyRotationError extends SpooledError
{
    public function __construct(private readonly ApiKey $newKey, SpooledError $previous)
    {
        parent::__construct(
            "The new API key {$newKey->id} was created, but the old one could not be deleted and is still active: "
            . $previous->getMessage(),
            $previous->statusCode,
            'OLD_KEY_STILL_ACTIVE',
            ['newKeyId' => $newKey->id],
            $previous->requestId,
            null,
            $previous,
        );
    }

    public function getNewKey(): ApiKey
    {
        return $this->newKey;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }
}
