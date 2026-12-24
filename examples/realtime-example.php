<?php

declare(strict_types=1);

/**
 * Realtime events example for the Spooled PHP SDK.
 *
 * This demonstrates subscribing to real-time job and queue events
 * using Server-Sent Events (SSE) or WebSocket.
 */

require_once __DIR__ . '/bootstrap.php';

use Spooled\SpooledClient;
use Spooled\Config\ClientOptions;
use Spooled\Errors\SpooledError;

// Create client
$client = new SpooledClient(new ClientOptions(
    apiKey: apiKey(),
    baseUrl: baseUrl(),
));

echo "=== Spooled Realtime Events Example ===\n\n";

// realtime() picks the transport: WebSocket when ratchet/pawl is installed, else
// SSE, which needs nothing extra. Events look the same on both.
$realtime = $client->realtime();
echo 'Transport: ' . ($realtime->isWebSocketAvailable() ? 'WebSocket' : 'SSE') . "\n";

// The short form, which blocks until $realtime->stop():
//
//     $realtime->subscribeToQueue('my-queue', function (array $event): void {
//         echo "{$event['name']}\n";
//     });
//
// The rest of this example uses the SSE client directly, for several handlers on
// one connection.
$sse = $realtime->sse();

// Every event of the organization
$sse->subscribe(function (array $event): void {
    $job = $event['data']['job_id'] ?? '-';
    $queue = $event['data']['queue_name'] ?? '-';
    echo "[{$event['name']}] job {$job}, queue {$queue}\n";
});

// One type of event
$sse->on('job.failed', function (array $event): void {
    echo "Job {$event['data']['job_id']} failed: {$event['data']['error']}\n";
});

// One queue ($sse->subscribeToJob($jobId, ...) for one job)
$sse->subscribeToQueue('realtime-test', function (array $event): void {
    echo "Event on realtime-test: {$event['name']}\n";
});

// The connection itself. The client reconnects on its own until stop().
$created = false;
$sse->on('connected', function () use ($client, &$created): void {
    echo "Connected. Listening for events (Ctrl+C to stop)...\n";

    // Something to see. Events are not repeated, so not before the connection is there.
    if (!$created) {
        $created = true;
        $job = $client->jobs->create(['queue' => 'realtime-test', 'payload' => ['test' => true]]);
        echo "Created test job {$job->id}\n";
    }
});

$sse->on('reconnecting', function (array $data): void {
    echo "Reconnecting (attempt {$data['attempt']}) in {$data['delay']} ms...\n";
});

if (function_exists('pcntl_async_signals')) {
    // Without this, PHP never runs the handlers and Ctrl+C does nothing.
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, fn () => $sse->stop());
    pcntl_signal(SIGINT, fn () => $sse->stop());
}

try {
    $sse->listen(); // blocks until stop()
} catch (SpooledError $e) {
    // A refused API key, for example. A lost connection does not end up here.
    echo "The API refused the stream: {$e->getMessage()}\n";
    exit(1);
}

$client->close();
echo "\nDone!\n";
