<?php

declare(strict_types=1);

namespace Spooled\Grpc;

use DateTimeInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * gRPC client for high-performance operations.
 *
 * Note: Requires ext-grpc, ext-protobuf, and google/protobuf packages.
 */
final class SpooledGrpcClient
{
    private readonly GrpcOptions $options;

    private readonly LoggerInterface $logger;

    private mixed $queueClient = null;

    private mixed $workerClient = null;

    /** Queue operations; null after close(). */
    public ?GrpcQueueResource $queue = null;

    /** Worker operations; null after close(). */
    public ?GrpcWorkersResource $workers = null;

    public function __construct(
        GrpcOptions $options,
        ?LoggerInterface $logger = null,
    ) {
        $this->options = $options;
        $this->logger = $logger ?? new NullLogger();
        $this->queue = new GrpcQueueResource($this);
        $this->workers = new GrpcWorkersResource($this);

        if (!$options->secure && $options->apiKey !== null && !$options->isLocalhost()) {
            $this->logger->warning('The API key is sent to ' . $options->address . ' without TLS (GrpcOptions::$secure is false)');
        }
    }

    /**
     * Check if gRPC support is available.
     */
    public static function isAvailable(): bool
    {
        return extension_loaded('grpc') && extension_loaded('protobuf');
    }

    /**
     * Connect and wait until the server can take calls. Optional: a call
     * connects by itself.
     *
     * @param DateTimeInterface|null $deadline Maximum time to wait; null for the call timeout
     * @throws RuntimeException if there is no connection by then
     */
    public function waitForReady(?DateTimeInterface $deadline = null): void
    {
        $this->ensureAvailable();
        $this->queue ??= new GrpcQueueResource($this);
        $this->workers ??= new GrpcWorkersResource($this);

        $readyBy = $deadline !== null
            ? (float) $deadline->format('U.u')
            : microtime(true) + ($this->options->timeout ?? GrpcOptions::DEFAULT_TIMEOUT);

        try {
            foreach ([$this->getQueueClient(), $this->getWorkerClient()] as $client) {
                $remaining = max(0.0, $readyBy - microtime(true));
                if (!$client->waitForReady((int) round($remaining * 1_000_000))) {
                    throw new RuntimeException('no connection before the deadline');
                }
            }

            $this->logger->debug('gRPC client ready', ['address' => $this->options->address]);
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Failed to connect to gRPC server at ' . $this->options->address . ': ' . $e->getMessage(),
                0,
                $e,
            );
        }
    }

    /**
     * Ensure gRPC is available.
     */
    private function ensureAvailable(): void
    {
        if (!self::isAvailable()) {
            throw new RuntimeException(
                'gRPC support requires ext-grpc and ext-protobuf extensions. ' .
                'Install with: pecl install grpc protobuf',
            );
        }
    }

    /**
     * Get or create the gRPC queue service client.
     */
    public function getQueueClient(): mixed
    {
        // A client that already exists (created below, or injected by a test
        // transport) is reused as is; only creating one needs the extensions.
        if ($this->queueClient !== null) {
            return $this->queueClient;
        }

        $this->ensureAvailable();

        if ($this->queueClient === null) {
            $credentials = $this->options->secure
                ? \Grpc\ChannelCredentials::createSsl()
                : \Grpc\ChannelCredentials::createInsecure();

            $clientClass = '\\Spooled\\V1\\QueueServiceClient';

            if (!class_exists($clientClass)) {
                throw new RuntimeException(
                    'gRPC stubs not generated. Run: php scripts/generate-grpc.php',
                );
            }

            $this->queueClient = new $clientClass(
                $this->options->address,
                [
                    'credentials' => $credentials,
                ],
            );
        }

        return $this->queueClient;
    }

    /**
     * Get or create the gRPC worker service client.
     */
    public function getWorkerClient(): mixed
    {
        if ($this->workerClient !== null) {
            return $this->workerClient;
        }

        $this->ensureAvailable();

        if ($this->workerClient === null) {
            $credentials = $this->options->secure
                ? \Grpc\ChannelCredentials::createSsl()
                : \Grpc\ChannelCredentials::createInsecure();

            $clientClass = '\\Spooled\\V1\\WorkerServiceClient';

            if (!class_exists($clientClass)) {
                throw new RuntimeException(
                    'gRPC stubs not generated. Run: php scripts/generate-grpc.php',
                );
            }

            $this->workerClient = new $clientClass(
                $this->options->address,
                [
                    'credentials' => $credentials,
                ],
            );
        }

        return $this->workerClient;
    }

    /**
     * Get metadata with authentication.
     *
     * @return array<string, array<string>>
     */
    public function getMetadata(): array
    {
        $metadata = [];

        if ($this->options->apiKey !== null) {
            $metadata['x-api-key'] = [$this->options->apiKey];
        }

        return $metadata;
    }

    /**
     * Get unary call options.
     *
     * @return array<string, int>
     */
    public function getCallOptions(): array
    {
        // Without a deadline a call could block for ever when the network drops packets.
        $timeout = $this->options->timeout ?? GrpcOptions::DEFAULT_TIMEOUT;

        return $timeout > 0 ? ['timeout' => max(1, (int) round($timeout * 1_000_000))] : [];
    }

    /**
     * Close the gRPC connection.
     */
    public function close(): void
    {
        if ($this->queueClient !== null) {
            $this->queueClient->close();
            $this->queueClient = null;
        }
        if ($this->workerClient !== null) {
            $this->workerClient->close();
            $this->workerClient = null;
        }
        $this->queue = null;
        $this->workers = null;
    }
}
