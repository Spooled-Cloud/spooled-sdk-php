<?php

declare(strict_types=1);

/**
 * Worker example for the Spooled PHP SDK.
 *
 * Handles one job at a time; start it several times for more. Needs the pcntl
 * and posix extensions. Stop it with Ctrl+C.
 */

require_once __DIR__ . '/bootstrap.php';

use Spooled\SpooledClient;
use Spooled\Config\ClientOptions;
use Spooled\Worker\SpooledWorker;
use Spooled\Worker\WorkerConfig;
use Spooled\Worker\JobContext;

// Create client
$client = new SpooledClient(new ClientOptions(
    apiKey: apiKey(),
    baseUrl: baseUrl(),
));

// Create worker
$worker = new SpooledWorker($client, new WorkerConfig(
    queueName: 'example-queue',
    pollInterval: 1000,  // 1 second (ms)
    leaseDuration: 30,   // seconds; renewed while the handler runs
    // Worker ids are global across all Spooled customers, so a fixed id such
    // as 'example-worker-01' may already be taken (409). Unset, the server
    // generates a unique one. To keep one id across restarts, set
    // SPOOLED_WORKER_ID to an id only you use (prefix + hostname + a random
    // suffix generated once).
    workerId: getenv('SPOOLED_WORKER_ID') ?: null,
));

// Register event handlers
$worker->on('started', function (array $data): void {
    echo "Worker started: {$data['workerId']}\n";
});

$worker->on('job:claimed', function (array $data): void {
    echo "Job claimed: {$data['jobId']}\n";
});

$worker->on('job:completed', function (array $data): void {
    echo "Job completed: {$data['jobId']}\n";
});

$worker->on('job:failed', function (array $data): void {
    echo "Job failed: {$data['jobId']} - {$data['error']}\n";
});

$worker->on('error', function (array $data): void {
    // A poll that failed (the worker goes on), or a job that could not be acknowledged.
    echo "Error: {$data['error']->getMessage()}\n";
});

$worker->on('stopped', function (array $data): void {
    echo "Worker stopped. Completed: {$data['completedJobs']}, Failed: {$data['failedJobs']}\n";
});

// Handle shutdown signals. stop() only requests the stop and returns, so it is
// safe here: the running job finishes and is acknowledged, then start() returns.
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, fn () => $worker->stop());
    pcntl_signal(SIGINT, fn () => $worker->stop());
}

echo "Starting worker...\n";

// Define job handler
$worker->process(function (JobContext $ctx): array {
    echo "Processing job {$ctx->jobId} from queue {$ctx->queueName}\n";
    echo "Payload: " . json_encode($ctx->payload) . "\n";

    // Simulate work
    sleep(1);

    // A stop was requested: the job may still finish and its result is sent,
    // but wrapping up early keeps it inside `shutdownTimeout`.
    if ($ctx->isShuttingDown()) {
        echo "Shutdown requested, finishing early\n";

        return ['processedAt' => date('c'), 'partial' => true];
    }

    echo "Job {$ctx->jobId} processed successfully\n";

    // Return result
    return [
        'processedAt' => date('c'),
        'success' => true,
    ];
});

// Start the worker (blocking)
$worker->start();
