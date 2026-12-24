<?php

declare(strict_types=1);

/**
 * A stand-in for the API, just enough for the examples: router script for
 * `php -S`. Everything it answers has the shape of the real API.
 */
$method = $_SERVER['REQUEST_METHOD'];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$now = gmdate('Y-m-d\TH:i:s\Z');

$answer = static function (int $status, mixed $data = null): void {
    http_response_code($status);
    header('Content-Type: application/json');
    if ($data !== null) {
        echo json_encode($data);
    }
};
$fail = static fn (int $status, string $code, string $message, array $details = []) => $answer($status, ['code' => $code, 'message' => $message, 'details' => $details]);

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') === 'Bearer sp_test_wrong') {
    $fail(401, 'UNAUTHORIZED', 'Invalid API key');

    return;
}

$job = ['id' => 'job-1', 'queue_name' => 'example-queue', 'status' => 'pending', 'payload' => ['a' => 1], 'priority' => 5, 'retry_count' => 0, 'max_retries' => 3, 'timeout_seconds' => 300, 'created_at' => $now];
$schedule = ['id' => 'sch-1', 'name' => 'daily-report', 'queue_name' => 'reports', 'cron_expression' => '0 0 9 * * *', 'is_active' => true, 'next_run_at' => $now];
// Cancelling a job works once; the file is the memory between requests.
$cancelled = $_SERVER['DOCUMENT_ROOT'] . '/cancelled-' . md5($path);
if ($path === '/api/v1/jobs' && $method === 'POST') {
    @unlink($_SERVER['DOCUMENT_ROOT'] . '/cancelled-' . md5('/api/v1/jobs/job-1'));
}

match (true) {
    $path === '/health' => $answer(200, ['status' => 'healthy', 'database' => true, 'cache' => true]),
    $path === '/api/v1/events' => (static function (): void {
        header('Content-Type: text/event-stream');
        echo ": connected\n\nevent: job.created\ndata: {\"type\":\"JobCreated\",\"data\":{\"job_id\":\"job-1\",\"queue_name\":\"realtime-test\"}}\n\n";
        // The stream ends here; the client reconnects like after a server restart.
    })(),
    $path === '/api/v1/jobs/claim' => $answer(200, ['jobs' => file_exists($cancelled) || !touch($cancelled) ? [] : [$job + ['lease_id' => 'lease-1']]]),
    $path === '/api/v1/jobs/stats' => $answer(200, ['pending' => 1, 'completed' => 0]),
    $path === '/api/v1/jobs' && $method === 'POST' && ($body['priority'] ?? 0) > 100 => $fail(400, 'VALIDATION_ERROR', 'priority', [['field' => 'priority', 'message' => 'Priority must be between -100 and 100', 'code' => 'range']]),
    $path === '/api/v1/jobs' && $method === 'POST' => $answer(201, ['id' => 'job-1', 'created' => !isset($body['idempotency_key']) || !file_exists($cancelled . $body['idempotency_key']) && touch($cancelled . $body['idempotency_key'])]),
    $path === '/api/v1/jobs' => $answer(200, [$job]),
    str_ends_with($path, '/00000000-0000-0000-0000-000000000000') => $fail(404, 'NOT_FOUND', 'Resource not found'),
    str_starts_with($path, '/api/v1/jobs/') && $method === 'DELETE' => file_exists($cancelled) ? $fail(409, 'CONFLICT', 'Job cannot be cancelled') : $answer(touch($cancelled) ? 204 : 500),
    preg_match('~/(complete|fail|heartbeat|deregister)$~', $path) === 1 => $answer(200, ['success' => true]),
    str_starts_with($path, '/api/v1/jobs/') => $answer(200, $job),
    $path === '/api/v1/queues/example-queue/stats' => $answer(200, ['queue_name' => 'example-queue', 'pending_jobs' => 1]),
    $path === '/api/v1/workers/register' => $answer(201, ['id' => 'worker-1', 'queue_name' => $body['queue_name'] ?? '', 'lease_duration_secs' => 30, 'heartbeat_interval_secs' => 10]),
    $path === '/api/v1/schedules' && $method === 'GET' => $answer(200, [$schedule]),
    str_ends_with($path, '/trigger') => $answer(200, ['job_id' => 'job-1', 'triggered_at' => $now]),
    str_ends_with($path, '/history') => $answer(200, [['id' => 'run-1', 'schedule_id' => 'sch-1', 'job_id' => 'job-1', 'status' => 'pending', 'started_at' => $now]]),
    str_ends_with($path, '/pause') => $answer(200, ['is_active' => false] + $schedule),
    str_starts_with($path, '/api/v1/schedules') => $method === 'DELETE' ? $answer(204) : $answer(200, $schedule),
    $path === '/api/v1/workflows' => $answer(201, ['workflow_id' => 'wf-1', 'status' => 'pending', 'job_ids' => array_map(static fn (array $step): array => ['key' => $step['key'], 'job_id' => 'job-' . $step['key']], $body['jobs'] ?? [])]),
    str_starts_with($path, '/api/v1/workflows/') => $answer(200, ['id' => 'wf-1', 'name' => 'order', 'status' => 'completed', 'progress' => ['total' => 1, 'completed' => 1], 'jobs' => [['id' => 'job-1', 'key' => 'validate-order', 'status' => 'completed']], 'dependencies' => []]),
    $path === '/api/v1/organizations' => $answer(200, [['id' => 'org-1', 'name' => 'n', 'slug' => 'n', 'plan_tier' => 'free']]),
    $path === '/api/v1/organizations/webhook-token' => $answer(200, ['webhook_token' => 'whk_1']),
    str_ends_with($path, '/custom') => ($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? '') === 'whk_1' ? $answer(200, ['job_id' => 'job-1', 'queue_name' => 'custom-webhooks', 'status' => 'pending']) : $fail(401, 'UNAUTHORIZED', 'Missing webhook token'),
    default => $fail(404, 'NOT_FOUND', "No route matches {$method} {$path}"),
};
