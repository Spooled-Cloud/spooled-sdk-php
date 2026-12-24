<?php

declare(strict_types=1);

namespace Spooled\Worker;

use InvalidArgumentException;

/**
 * Worker configuration options.
 *
 * Matches Node.js SDK SpooledWorkerOptions.
 */
final readonly class WorkerConfig
{
    public const DEFAULT_CONCURRENCY = 5;

    public const DEFAULT_POLL_INTERVAL = 1000; // ms

    public const DEFAULT_LEASE_DURATION = 30; // seconds

    public const DEFAULT_HEARTBEAT_FRACTION = 0.5;

    public const DEFAULT_SHUTDOWN_TIMEOUT = 30000; // ms

    public const DEFAULT_HEARTBEAT_INTERVAL = 15000; // ms

    public function __construct(
        /** Queue name to process jobs from */
        public string $queueName,
        /**
         * Capacity advertised at registration (`maxConcurrency`). The PHP runtime
         * runs one handler at a time and claims one job per poll, whatever this
         * says; run several worker processes for parallelism.
         */
        public int $concurrency = self::DEFAULT_CONCURRENCY,
        /** Poll interval in milliseconds; zero or less waits 100 ms */
        public int $pollInterval = self::DEFAULT_POLL_INTERVAL,
        /** Lease duration in seconds, 5 to 3600 */
        public int $leaseDuration = self::DEFAULT_LEASE_DURATION,
        /** Heartbeat fraction of lease duration */
        public float $heartbeatFraction = self::DEFAULT_HEARTBEAT_FRACTION,
        /**
         * Milliseconds the running handler may keep going after stop() before it
         * is aborted and its job failed with "Worker shutdown timeout".
         */
        public int $shutdownTimeout = self::DEFAULT_SHUTDOWN_TIMEOUT,
        /**
         * Worker heartbeat interval in milliseconds. It keeps being sent from the
         * lease renewal child while a handler runs.
         */
        public int $heartbeatInterval = self::DEFAULT_HEARTBEAT_INTERVAL,
        /** Worker hostname */
        public ?string $hostname = null,
        /** Worker type identifier */
        public string $workerType = 'php',
        /** Worker version */
        public ?string $version = null,
        /** Additional metadata */
        /** @var array<string, mixed>|null */
        public ?array $metadata = null,
        /** @deprecated Has no effect: call start(), which blocks, yourself. */
        public bool $autoStart = false,
        /**
         * Stable worker identity, 1-128 characters from `[A-Za-z0-9._-]`.
         *
         * Set it and registration becomes an upsert: a restarting process
         * reuses the row it already owns instead of leaving the old one holding
         * a plan worker-cap slot until the stale-worker reaper clears it about
         * two minutes later. Worker ids are global across all Spooled
         * organizations, so the value must be unique to you as well as stable:
         * a fixed name or a bare hostname may already be taken (HTTP 409,
         * `ConflictError`). Use a prefix, the hostname and a random suffix
         * generated once and kept in your config - never a PID or a UUID
         * generated at every start. Leave it null and the server generates a
         * unique id.
         */
        public ?string $workerId = null,
    ) {
        // Values the API refuses on every claim, or with which nothing is ever
        // claimed: the worker used to start and log the same error forever.
        if (trim($this->queueName) === '') {
            throw new InvalidArgumentException('queueName must not be empty.');
        }
        if ($this->concurrency < 1) {
            throw new InvalidArgumentException('concurrency must be at least 1.');
        }
        if ($this->leaseDuration < 5 || $this->leaseDuration > 3600) {
            throw new InvalidArgumentException('leaseDuration must be between 5 and 3600 seconds.');
        }
        if ($this->heartbeatFraction <= 0 || $this->heartbeatFraction >= 1) {
            throw new InvalidArgumentException('heartbeatFraction must be greater than zero and less than one.');
        }
    }

    /**
     * Create from array (for convenience).
     *
     * @param array<string, mixed> $options
     */
    public static function fromArray(array $options): self
    {
        return new self(
            queueName: (string) ($options['queueName'] ?? $options['queue'] ?? ''),
            concurrency: (int) ($options['concurrency'] ?? self::DEFAULT_CONCURRENCY),
            pollInterval: (int) ($options['pollInterval'] ?? self::DEFAULT_POLL_INTERVAL),
            leaseDuration: (int) ($options['leaseDuration'] ?? self::DEFAULT_LEASE_DURATION),
            heartbeatFraction: (float) ($options['heartbeatFraction'] ?? self::DEFAULT_HEARTBEAT_FRACTION),
            shutdownTimeout: (int) ($options['shutdownTimeout'] ?? self::DEFAULT_SHUTDOWN_TIMEOUT),
            heartbeatInterval: (int) ($options['heartbeatInterval'] ?? self::DEFAULT_HEARTBEAT_INTERVAL),
            hostname: isset($options['hostname']) ? (string) $options['hostname'] : null,
            workerType: (string) ($options['workerType'] ?? 'php'),
            version: isset($options['version']) ? (string) $options['version'] : null,
            metadata: isset($options['metadata']) && is_array($options['metadata']) ? $options['metadata'] : null,
            autoStart: (bool) ($options['autoStart'] ?? false),
            workerId: isset($options['workerId']) ? (string) $options['workerId'] : null,
        );
    }
}
