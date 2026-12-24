<?php

declare(strict_types=1);

namespace Spooled\Worker;

use DateTimeImmutable;
use Spooled\Types\ClaimedJob;

/**
 * Active job tracking.
 */
final class ActiveJob
{
    public function __construct(
        public readonly ClaimedJob $job,
        public readonly DateTimeImmutable $startedAt,
        public bool $cancelled = false,
    ) {
    }
}
