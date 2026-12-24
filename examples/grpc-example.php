<?php

declare(strict_types=1);

/**
 * gRPC transport example for the Spooled PHP SDK.
 *
 * Requirements:
 * - ext-grpc (pecl install grpc)
 * - ext-protobuf (pecl install protobuf)
 * (the grpc/grpc and google/protobuf Composer packages come with the SDK)
 *
 * Besides API_KEY and BASE_URL, set GRPC_ADDRESS (localhost:50051, or
 * grpc.spooled.cloud:443 for the hosted service).
 */

require_once __DIR__ . '/bootstrap.php';

use Spooled\SpooledClient;
use Spooled\Config\ClientOptions;
use Spooled\Grpc\SpooledGrpcClient;
use Spooled\Grpc\GrpcOptions;

// Check if gRPC is available
if (!SpooledGrpcClient::isAvailable()) {
    echo "gRPC support requires ext-grpc and ext-protobuf extensions.\n";
    echo "Install with: pecl install grpc protobuf\n";
    exit(1);
}

// Method 1: Create gRPC client via main client
$client = new SpooledClient(new ClientOptions(
    apiKey: apiKey(),
    baseUrl: baseUrl(),
    grpcAddress: $address = setting('GRPC_ADDRESS', 'localhost:50051 (or grpc.spooled.cloud:443)'),
));

try {
    // Get gRPC client (lazy initialized)
    $grpc = $client->grpc();

    // Wait for connection
    $grpc->waitForReady(new DateTimeImmutable('+10 seconds'));
    echo "gRPC connected!\n";

    // Enqueue via gRPC
    $result = $grpc->queue->enqueue([
        'queueName' => 'grpc-test-queue',
        'payload' => [
            'message' => 'Hello from gRPC!',
            'timestamp' => time(),
        ],
        'priority' => 5,
    ]);

    echo "Created job via gRPC: {$result['jobId']}\n";

    // Get queue stats via gRPC
    $stats = $grpc->queue->getStats([
        'queueName' => 'grpc-test-queue',
    ]);

    echo "Queue stats - pending: {$stats['pending']}, completed: {$stats['completed']}\n";

    // Close gRPC connection
    $grpc->close();
    echo "gRPC connection closed.\n";

} catch (\Throwable $e) {
    echo "Error: {$e->getMessage()}\n";
    exit(1);
}

// Method 2: Create standalone gRPC client
echo "\n--- Standalone gRPC client ---\n";

$grpcClient = new SpooledGrpcClient(new GrpcOptions(
    address: $address,
    apiKey: apiKey(),
    // TLS everywhere but on this machine.
    secure: preg_match('/^(localhost|127\.0\.0\.1|\[::1\]):/', $address) !== 1,
));

try {
    $grpcClient->waitForReady();

    // Register a worker via gRPC
    $worker = $grpcClient->workers->register([
        'queueName' => 'grpc-test-queue',
        'hostname' => gethostname() ?: 'php-worker',
    ]);

    echo "Registered worker via gRPC: {$worker['workerId']}\n";

    // Send heartbeat
    $heartbeat = $grpcClient->workers->heartbeat([
        'workerId' => $worker['workerId'],
        'currentJobs' => 0,
        'status' => 'healthy',
    ]);

    echo "Heartbeat acknowledged: " . ($heartbeat['acknowledged'] ? 'yes' : 'no') . "\n";

    // Deregister worker
    $grpcClient->workers->deregister([
        'workerId' => $worker['workerId'],
    ]);

    echo "Worker deregistered.\n";

} catch (\Throwable $e) {
    echo "Error: {$e->getMessage()}\n";
    exit(1);
} finally {
    $grpcClient->close();
}

echo "\nDone!\n";
