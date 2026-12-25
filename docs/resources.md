# Resources Reference

This is a complete reference for all SDK resources and their methods.

## Jobs

### Create Job

```php
$job = $client->jobs->create([
    'queue' => 'my-queue',             // Required: target queue
    'payload' => ['data' => 'value'],  // Required: job data (array)

    // Optional
    'priority' => 5,                    // -100 to 100 (default: 0)
    'maxRetries' => 3,                  // Retry attempts (default: the queue's, else 3)
    'timeoutSeconds' => 300,            // Job timeout (default: the queue's, else 300)
    'scheduledAt' => new DateTimeImmutable('+1 hour'), // Delay execution (or an RFC 3339 string)
    'expiresAt' => new DateTimeImmutable('+1 day'),    // Drop the job if it has not started by then
    'parentJobId' => 'job_id',          // Wait until this job has completed
    'idempotencyKey' => 'unique-key',   // Prevent duplicates
    'tags' => ['env' => 'prod'],        // For filtering; any JSON
]);

echo "Job ID: {$job->id}\n";
echo $job->created ? "new\n" : "idempotent hit\n";
```

A job has no `metadata` and no list of `dependencies`; the API ignores both, and the
SDK reports them as deprecated. Use `payload` or `tags`, and `parentJobId` or a
workflow. An empty PHP array is sent as `[]`; pass `new stdClass()` for `{}`.

### Create and Get (returns full job)

```php
$job = $client->jobs->createAndGet([
    'queue' => 'my-queue',
    'payload' => ['task' => 'process'],
]);
// Returns complete Job object with all fields
```

### List Jobs

```php
$result = $client->jobs->list([
    'queue' => 'my-queue',              // Optional: filter by queue
    'status' => ['failed', 'deadletter'], // Optional: one status, 'a,b', or a list (strings or JobStatus cases)
    'q' => 'invoice',                   // Optional: id prefix, or text in the queue name / payload.job_type
    'jobType' => 'send-email',          // Optional: exact payload.job_type
    'createdAfter' => new DateTimeImmutable('-1 day'), // Optional: RFC 3339 string or DateTimeInterface
    'createdBefore' => new DateTimeImmutable('now'),         // Optional: created before this instant
    'tag' => 'billing',                 // Optional: a single tag
    'limit' => 10,                      // Pagination limit (1-100, default 50)
    'offset' => 0,                      // Pagination offset
]);

foreach ($result->jobs as $job) {
    echo "{$job->id}: {$job->status}\n";
}

$result->hasMore; // from the API's X-Has-More header
```

Statuses: `pending`, `scheduled`, `processing`, `completed`, `failed`,
`deadletter`, `cancelled`. A `createdAfter`/`createdBefore` that is not RFC 3339,
or an unknown status, is a `ValidationError` (400). `Job::$status` is a plain
string, so a status the API adds later still parses.

A list has summaries: no payload, and no job timeout. `$job->payload` is `[]` there, and
`$job->wasSent('payload')` is false; `$client->jobs->get($job->id)` has it. `updatedAt`
is filled from API 0.1.135.

### Job History

```php
$history = $client->jobs->history('job_id', [
    'order' => 'asc',   // 'asc' (default, oldest first) or 'desc'
    'limit' => 100,     // 1-500, default 100
    'offset' => 0,
]);

foreach ($history->events as $event) {
    // JobHistoryEvent: id, jobId, eventType, workerId, details (any JSON), createdAt
    echo "{$event->createdAt} {$event->eventType}\n";
}
$history->hasMore; // from the API's X-Has-More header
```

A job of another organization, or one in a queue outside the API key's scope,
is a `NotFoundError`.

### Get Job

```php
$job = $client->jobs->get('job_id');
// Returns: Job object with id, queueName, status, payload, priority, etc.
```

### Cancel Job

```php
$client->jobs->cancel('job_id');
```

This calls `DELETE /jobs/{id}`. Only pending or scheduled jobs can be cancelled; a job a worker is already processing is not interrupted.

### Retry Job

```php
$job = $client->jobs->retry('job_id'); // the same job, back in its queue
echo "{$job->id} is {$job->status}\n";
```

### Boost Priority

```php
$result = $client->jobs->boostPriority('job_id', 10); // Set the priority to 10
echo "{$result['oldPriority']} -> {$result['newPriority']}\n";
```

### Get Statistics

```php
$stats = $client->jobs->getStats();
echo "Pending: {$stats->pending}\n";
echo "Processing: {$stats->processing}\n";
echo "Completed: {$stats->completed}\n";
echo "Failed: {$stats->failed}\n";
```

### Bulk Enqueue

```php
$result = $client->jobs->bulkEnqueue([
    'queueName' => 'my-queue',
    'jobs' => [
        ['payload' => ['n' => 1]],
        ['payload' => ['n' => 2], 'priority' => 10],
        ['payload' => ['n' => 3], 'maxRetries' => 5],
        ['payload' => ['n' => 4], 'scheduledAt' => new DateTimeImmutable('+1 hour')],
    ],
    // Optional, for jobs that do not say otherwise:
    'defaultPriority' => 0,
    'defaultMaxRetries' => 3,
    'defaultTimeoutSeconds' => 300,
]);
// $result->succeeded: entries with index, jobId, and created
// $result->failed: entries with index and error (and mayExist, see below)
// $result->successCount: 4
// $result->failureCount: 0
```

A job takes `payload`, `priority`, `idempotencyKey`, `scheduledAt`, `maxRetries` and
`timeoutSeconds`. The API knows the last two only for a whole batch, so jobs that
differ in them are sent in one request per combination. For `tags`, `expiresAt` or a
parent job use `create()`.

All of these requests are checked before the first one leaves. If a later one fails all
the same (a rate limit, a lost connection), `bulkEnqueue()` returns the jobs that were
created in `$result->succeeded` and the others in `$result->failed`. Send only those
again. An entry with `'mayExist' => true` belongs to a request whose answer was lost: its
job may have been created, so give such jobs an `idempotencyKey` if they must not run
twice. When nothing was created, the error is thrown.

### Batch Status

```php
$result = $client->jobs->batchStatus(['job_1', 'job_2', 'job_3']); // at most 100 ids
foreach ($result->statuses as $job) {
    echo "{$job->id}: {$job->status}\n"; // unknown ids are left out
}
```

### Claim Jobs (for workers)

```php
// $workerId is the id from workers->register() (see Register Worker)
$result = $client->jobs->claim([
    'queueName' => 'my-queue',
    'workerId' => $workerId,
    'limit' => 10,
    'leaseDurationSecs' => 300,
]);
// $result->jobs: array of ClaimedJob objects; preserve each $job->leaseId
// count($result->jobs): number claimed
```

### Complete Job

```php
$client->jobs->complete('job_id', [
    'workerId' => $workerId,
    'result' => ['success' => true],
    'leaseId' => $claimedJob->leaseId, // required: the lease id the claim returned
]);
```

`complete`, `fail` and `heartbeat` require the claimed job's `leaseId`; without
it the API answers 422 (`ValidationError`, ``Field `lease_id` is required``).

`complete`, `fail` and `heartbeat` are retried on network errors, timeouts and 5xx
(bounded by the client's `RetryConfig`); they are fenced by the lease. When the answer to
the first attempt was lost and the job turns out to be completed, `complete` succeeds;
any other `409` is a `ConflictError`.

### Fail Job

```php
$client->jobs->fail('job_id', [
    'workerId' => $workerId,
    'error' => 'Something went wrong',
    'leaseId' => $claimedJob->leaseId, // required: the lease id the claim returned
]);
```

The SDK sends `Job failed` for an empty error, cuts a longer one to 4096 bytes, which
is what the API stores (never in the middle of a multi-byte character), and removes NUL
characters.

### Release Job

A claimed job that will not be run can be given back: it can be claimed again at once
and no retry is counted (API 0.1.134 or later; an older server answers 404).

```php
$client->jobs->release('job_id', [
    'workerId' => $workerId,
    'leaseId' => $claimedJob->leaseId,
]);
```

A second release, or one after the lease was lost, is a `409` (`ConflictError`).

### Heartbeat

```php
$client->jobs->heartbeat('job_id', [
    'workerId' => $workerId,
    'leaseDurationSecs' => 300,
    'leaseId' => $claimedJob->leaseId, // required: the lease id the claim returned
]);
```

### Dead Letter Queue

`queue` is accepted as an alias of `queueName` everywhere below. Retry and purge
act on every queue of the organization when no queue is named.

```php
// List DLQ jobs (same filters as jobs->list() except status; hasMore from X-Has-More)
$dlqJobs = $client->jobs->dlq->list([
    'queue' => 'my-queue',
    'limit' => 50,
]);

// Retry specific jobs or a bounded queue batch
$client->jobs->dlq->retry([
    'jobIds' => ['job_1', 'job_2'],
]);
$client->jobs->dlq->retry([
    'queue' => 'my-queue',
    'limit' => 50,
]);

// Purge DLQ (confirmation is required)
$client->jobs->dlq->purge([
    'queue' => 'my-queue',
    'confirm' => true,
]);
```

---

## Queues

### List Queues

```php
$queues = $client->queues->list();
foreach ($queues->queues as $queue) {
    echo "{$queue->name}: " . ($queue->paused ? 'paused' : 'active') . "\n";
}
```

### Get Queue Config

```php
$config = $client->queues->get('my-queue');
```

### Update Queue Config

```php
$client->queues->updateConfig('my-queue', [
    'maxRetries' => 5,
    'defaultTimeout' => 600,
    'rateLimit' => 100,   // stored and returned, but NOT enforced: workers are not throttled by it
    'enabled' => true,
]);
```

### Get Queue Stats

```php
$stats = $client->queues->getStats('my-queue');
echo "Pending: {$stats->pending}\n";
echo "Processing: {$stats->claimed}\n";
echo "Dead-lettered now: {$stats->deadletter}\n";
echo "Completed / failed (24 h): {$stats->completed} / {$stats->failed}\n";
echo "Oldest pending job: " . ($stats->maxJobAgeSeconds ?? 0) . " s\n";
```

`$total`, `$cancelled`, `$scheduled` and `$throughput` have no API counterpart
and are always 0 (deprecated, kept for compatibility).

### Pause Queue

```php
$client->queues->pause('my-queue', ['reason' => 'Maintenance window']);
```

### Resume Queue

```php
$client->queues->resume('my-queue');
```

---

## Schedules

### Create Schedule

```php
$schedule = $client->schedules->create([
    'name' => 'Daily Report',
    'cronExpression' => '0 0 9 * * *',    // 6-field cron (with seconds)
    'timezone' => 'America/New_York',
    'queueName' => 'reports',
    'payloadTemplate' => ['type' => 'daily'],
    'enabled' => true,
]);
```

### List Schedules

```php
$schedules = $client->schedules->list();
```

`$schedule->lastRunStatus` (API 0.1.135) is `running`, `success`, `failed`, or null for a
schedule that never ran. The result of `create()` has only part of a schedule:
`$schedule->wasSent('maxRetries')` is false where a property holds a default.

### Get Schedule

```php
$schedule = $client->schedules->get('schedule_id');
```

### Update Schedule

```php
$client->schedules->update('schedule_id', [
    'cronExpression' => '0 0 8 * * *',
    'enabled' => false, // or 'paused' => true, or 'isActive' => false
]);
```

The queue of a schedule cannot be changed.

### Delete Schedule

```php
$client->schedules->delete('schedule_id');
```

### Pause/Resume

```php
$client->schedules->pause('schedule_id');
$client->schedules->resume('schedule_id');
```

### Trigger Manually

```php
$result = $client->schedules->trigger('schedule_id');
echo "Job ID: {$result['jobId']}\n";
```

### Get History

```php
$runs = $client->schedules->history('schedule_id', ['limit' => 10]); // newest first, at most 500
foreach ($runs as $run) {
    // $run->duration in seconds, null until the run has finished
    echo "{$run->executedAt} {$run->status} {$run->jobId} {$run->jobStatus}\n";
}
```

---

## Workflows

### Create Workflow

Submit the complete DAG in one call; dependencies reference job keys:

```php
$workflow = $client->workflows->create([
    'name' => 'ETL Pipeline',
    'description' => 'Extract, transform, load data',
    'jobs' => [
        ['key' => 'extract', 'queue' => 'etl', 'payload' => ['step' => 'extract']],
        [
            'key' => 'transform',
            'queue' => 'etl',
            'payload' => ['step' => 'transform'],
            'dependsOn' => ['extract'],
        ],
    ],
]);
```

There are no `addJob()` or `start()` methods; creation submits the graph. See [workflows.md](workflows.md) for dependency inspection and mutation methods.

### Get Workflow Status

```php
$status = $client->workflows->get($workflow->id);
echo "Status: {$status->status}\n";
echo "Progress: {$status->completedJobs}/{$status->totalJobs}\n";
```

### Cancel Workflow

```php
$client->workflows->cancel($workflow->id);
```

### Retry Failed Workflow

```php
$client->workflows->retry($workflow->id);
```

### List Workflows

```php
$workflows = $client->workflows->list([
    'status' => 'running',
    'limit' => 50,
]);
```

---

## Webhooks (Outgoing)

### Create Webhook

```php
use Spooled\Types\WebhookEvent;
use Spooled\Types\WebhookFormat;

$webhook = $client->webhooks->create([
    'name' => 'Slack Notifications',
    'url' => 'https://hooks.slack.com/...',
    'events' => ['job.completed', 'job.failed', WebhookEvent::JOB_DEADLETTERED],
    'secret' => 'hmac-secret',
    'enabled' => true,
    'format' => WebhookFormat::SLACK,   // 'json' (default), 'slack', 'discord' or 'teams'
]);
echo $webhook->format; // "slack"
```

Events: `job.created`, `job.started`, `job.completed`, `job.failed`,
`job.cancelled`, `job.deadlettered`, `job.retried`, `queue.paused`,
`queue.resumed`, `worker.registered`, `worker.deregistered`,
`schedule.triggered`, `workflow.completed`, `workflow.failed`,
`workflow.cancelled` (API 0.1.135; the body of `workflow.failed`, status `cancelled`) (one
`WebhookEvent` case each; strings work the same). `format` decides the delivery
body: `json` is the signed envelope (`id`, `event`, `created_at`, `data`);
`slack`, `discord` and `teams` send the message that service's incoming webhook
URL accepts. An unknown event or format is a `ValidationError` (400).
`Webhook::$events` and `Webhook::$format` are read back as plain strings.

### List Webhooks

```php
$webhooks = $client->webhooks->list();
```

### Get/Update/Delete

```php
$wh = $client->webhooks->get('webhook_id');
$client->webhooks->update('webhook_id', ['enabled' => false]);
$client->webhooks->update('webhook_id', ['format' => 'teams', 'events' => ['workflow.failed']]);
$client->webhooks->delete('webhook_id');
```

`secret` is three-state on update, and null is destructive:

```php
// Omit the key: the current signing secret is kept.
$client->webhooks->update('webhook_id', ['url' => 'https://new-host/hook']);

// Explicit null: the secret is CLEARED. Deliveries then go out unsigned, with
// no X-Spooled-Signature header, and a receiver that verifies signatures will
// reject every one of them.
$client->webhooks->update('webhook_id', ['secret' => null]);

// A string replaces the secret.
$client->webhooks->update('webhook_id', ['secret' => 'new-hmac-secret']);
```

Build the params array from only the keys you mean to change. Serialising a whole webhook back, or assembling params from a form or config where an unset field becomes null, now wipes the secret.

### Auto-Disable and Recovery

After 20 consecutive failed deliveries the webhook is disabled automatically: `enabled` becomes `false` and `lastStatus` becomes `"auto_disabled"`. It receives no events until it is enabled again.

```php
$wh = $client->webhooks->get('webhook_id');

if ($wh->lastStatus === 'auto_disabled') {
    // Fix the endpoint first, then re-enable.
    $client->webhooks->enable('webhook_id');   // PUT with ['enabled' => true]
}
```

Re-enabling is charged against the plan webhook cap, so it can fail with `HTTP 429` (`RateLimitError`) and `errorCode` `"QUOTA_EXCEEDED"`.

`$wh->failureCount` counts consecutive failed *deliveries*, not individual retry attempts, so the same amount of breakage shows a number roughly 5x smaller than a per-attempt count. Any successful delivery resets it to 0, including a successful manual retry.

### Test Webhook

```php
$result = $client->webhooks->test('webhook_id');
echo "Success: " . ($result->success ? 'yes' : 'no') . "\n";
```

### Get Deliveries

```php
$deliveries = $client->webhooks->getDeliveries('webhook_id'); // the newest 100
```

Delivery history is retained, not permanent. Rows are removed once they pass the plan's history retention window - free 1 day, starter 7 days, pro 30 days, enterprise 90 days - and only the newest 100 deliveries per webhook are readable. Copy anything you need to keep into your own store.

### Retry Delivery

```php
$result = $client->webhooks->retryDelivery('webhook_id', 'delivery_id');
echo "Success: " . ($result->success ? 'yes' : 'no') . "\n";
echo $result->message . "\n";
```

The delivery must still be inside the retention window; once its row is swept there is nothing left to retry.

---

## Workers

### List Workers

```php
$workers = $client->workers->list(['limit' => 100, 'offset' => 0]);
// $workers->hasMore: another page follows (API 0.1.135; at most 100 per page)
```

### Get Worker

```php
$worker = $client->workers->get('worker_id');
echo "{$worker->jobsProcessed} completed, {$worker->jobsFailed} failed\n";
```

`jobsProcessed` counts jobs the worker completed; `jobsFailed` counts the
failures it reported (each retry it caused and each dead-letter; jobs released
by a lease-expiry sweep are not counted). `workers->list()` carries both too.
Both are null on a registration response.

### Register Worker

```php
$registration = $client->workers->register([
    'queueName' => 'my-queue',                     // required
    'hostname' => gethostname() ?: 'php-worker',   // required
    'maxConcurrency' => 10,                        // optional, default 5
    'workerType' => 'php',                         // optional
    // 'workerId' => ...,                           // optional, see below
]);
// $registration->id
// $registration->heartbeatIntervalSecs
```

Worker ids belong to your organization (API 0.1.134 or later; before that, all customers shared them).

A stable `workerId` (1-128 chars, `[A-Za-z0-9._-]`) makes registration an upsert, so a restarting process reuses the row it already owns, and re-registering an id you own is not charged against the plan worker cap. Processes that run at the same time need different ids; never use a PID or a UUID generated at every start.

Omit `workerId` and the server mints a UUID instead, as before. Each restart then leaves the previous row holding a worker-cap slot until it has been silent for 90 seconds (two minutes before API 0.1.135), which is enough for a crash-looping worker on a tight plan to quota itself out of registering.

### Heartbeat

```php
$client->workers->heartbeat('worker_id', [
    'currentJobs' => 5, // default 0
    'status' => 'healthy',
]);
```

### Deregister

```php
$client->workers->deregister('worker_id');
```

---

## API Keys

### List Keys

```php
$keys = $client->apiKeys->list(['limit' => 100, 'offset' => 0]); // at most 100, newest first
$keys->hasMore; // from the API's X-Has-More header
// The keys themselves are never shown again: $key->key is null here.
```

`$key->lastUsedAt` is coarse: the API writes it at most once per key per five minutes, not once per request, so it can be up to five minutes behind. It answers "has this key been used lately", not "did that request just happen" - rotation tooling should allow a margin wider than the write interval before treating a key as unused.

### Create Key

```php
$result = $client->apiKeys->create([
    'name' => 'Production API Key',
    'queues' => ['queue-1', 'queue-2'],  // Optional: restrict to queues
    'rateLimit' => 1000,  // requests per MINUTE for this key (can only lower the plan limit)
]);
// IMPORTANT: $result->key is only shown once!
```

### Update Key

```php
$client->apiKeys->update('key_id', [
    'name' => 'Updated Name',
    'rateLimit' => 2000,
]);
```

### Revoke Key

```php
$client->apiKeys->revoke('key_id');
```

### Regenerate Key

Creates a key with the same name, queues, rate limit and expiry, then deletes the old one:

```php
use Spooled\Errors\KeyRotationError;

try {
    $newKey = $client->apiKeys->regenerate('key_id');
} catch (KeyRotationError $e) {
    // The new key exists, but the old one could not be deleted and still works.
    $newKey = $e->getNewKey();
    // Revoke 'key_id' again later.
}
// IMPORTANT: $newKey->key is only shown once!
```

---

## Organizations

### Create Organization

```php
$result = $client->organizations->create([
    'name' => 'My Company',
    'slug' => 'my-company',
    'billingEmail' => 'billing@company.com',
]);
// $result->organization
// $result->apiKey (full key - save this!)
```

### Get Usage

```php
$usage = $client->organizations->getUsage();
echo "Plan: {$usage->plan}\n";
echo "Jobs today: {$usage->usage->jobsToday->current}\n";
echo "Active jobs: {$usage->usage->activeJobs->current}\n";
```

### List Organizations

```php
$orgs = $client->organizations->list();
```

### Check Slug Availability

```php
$result = $client->organizations->checkSlug('my-company');
echo "Available: " . ($result['available'] ? 'yes' : 'no') . "\n";
echo "Suggestion: " . ($result['suggestion'] ?? '') . "\n";
```

### Generate Slug

```php
$slug = $client->organizations->generateSlug('My Company Name');
echo "Slug: {$slug}\n";
```

### Verify the Billing Email

```php
$state = $client->organizations->startBillingEmailVerification(); // sends a 6-digit code
if ($state['status'] === 'code_sent') {
    $state = $client->organizations->verifyBillingEmail($code);   // status 'verified'
}
```

---

## Billing

### Get Status

```php
$status = $client->billing->getStatus();
echo "Plan: {$status->planTier}\n";
```

### Create Portal Session

```php
$portal = $client->billing->createPortal([
    'returnUrl' => 'https://yourapp.com/billing',
]);
// Redirect user to $portal->url
```

### Create Checkout Session

```php
$checkout = $client->billing->createCheckout(['plan' => 'starter']); // or 'pro'
// Redirect user to $checkout['url']
```

---

## Authentication

### Login with API Key

```php
use Spooled\Config\ClientOptions;
use Spooled\SpooledClient;

$result = $client->auth->login('sp_live_...');
// $result->accessToken
// $result->refreshToken

// Use JWT for subsequent requests
$jwtClient = new SpooledClient(
    new ClientOptions(accessToken: $result->accessToken)
);
```

### Login with an Emailed Code

```php
$client->auth->emailStart('you@example.com');
// On a server with Cloudflare Turnstile, pass the widget's answer too:
// $client->auth->emailStart('you@example.com', $turnstileToken);

$result = $client->auth->emailVerify('you@example.com', $code);
```

### Validate Token

```php
$result = $client->auth->validate($accessToken);
echo "Valid: " . ($result->valid ? 'yes' : 'no') . "\n";
echo "Organization: {$result->organizationId}\n";
```

### Refresh Token

```php
$result = $client->auth->refresh($refreshToken);
$newAccessToken = $result->accessToken;
```

### Get Current Session

```php
$me = $client->auth->me(); // Requires JWT token
echo "Organization: {$me->organizationId}\n";
echo "API key: {$me->apiKeyId}\n";
```

### Logout

```php
$client->auth->logout(); // sends the stored refresh token so /auth/refresh cannot mint a new pair
```

---

## Dashboard

### Get Dashboard Data

```php
$dashboard = $client->dashboard->getStats();
// $dashboard->totalJobs
// $dashboard->queues
// $dashboard->system
// $dashboard->recentActivity
```

---

## Health & Metrics

### Health Check

```php
$health = $client->health->check();
echo "Status: {$health->status}\n";

// The public health endpoint may omit version, so this property is nullable.
if ($health->version !== null) {
    echo "Version: {$health->version}\n";
}
```

Do not use the public health response as deployment proof. For authenticated operational checks, read the backend version from dashboard data when the server supplies it:

```php
$dashboard = $client->dashboard->getStats();
$version = $dashboard->system['version'] ?? null;
```

### Readiness

```php
$ready = $client->health->isReady();
echo "Ready: " . ($ready ? 'yes' : 'no') . "\n";
```

### Prometheus Metrics

```php
$metrics = $client->metrics->get();
// Raw Prometheus metrics text
```

These are the service's own operator-level metrics, not per-tenant metrics: Spooled has no tenant-facing Prometheus endpoint or alert rules. Self-hosters scrape this endpoint. When the server sets `METRICS_TOKEN` (Spooled Cloud does), `/metrics` takes only that token and answers 401 to an API key.

---

## Admin API

Requires `adminKey` in client config.

Only the methods below use the admin key. The other methods of `$client->admin`
(`listJobs()`, `getJob()`, `cancelJob()`, `listWorkers()`, `getWorker()`,
`deregisterWorker()`, `listQueues()`, `purgeQueue()`, `listSchedules()`,
`listWorkflows()`) call the ordinary routes and act on the organization of the
client's own API key.

### List Organizations

```php
$orgs = $client->admin->listOrganizations([
    'planTier' => 'pro',
    'limit' => 10,
]);
```

### Get Organization

```php
$org = $client->admin->getOrganization('org_id');
```

### Update Organization

```php
$client->admin->updateOrganization('org_id', [
    'planTier' => 'enterprise',
]);
```

The name cannot be changed here. Custom limits replace the ones set before; an empty
array resets the organization to the limits of its plan:

```php
$client->admin->setOrganizationLimits('org_id', ['maxActiveJobs' => 5000]);
$client->admin->setOrganizationLimits('org_id', []);
```

### Create Organization

```php
$result = $client->admin->createOrganization([
    'name' => 'My Company',
    'slug' => 'my-company',
    'planTier' => 'pro', // optional, default free
]);
// $result->organization, $result->apiKey->key (only shown once!)
```

### Reset Usage Counters, List Plans

```php
$client->admin->resetUsage('org_id');
$plans = $client->admin->listPlans(); // one array of limits per tier
```

### Get Admin Stats

```php
$stats = $client->admin->getStats();
```

### Create API Key for Organization

```php
$apiKey = $client->admin->createApiKey('org_id', [
    'name' => 'Admin-created key',
    'queues' => ['reports.*'], // optional, default all
]);
// $apiKey->key is only shown once!
```

---

## Webhook Ingestion (Incoming)

For receiving webhooks from external services.

### Custom Webhook

`POST /webhooks/{org_id}/custom` is the only ingestion route. It creates a job and
needs the organization's webhook token (`organizations->getWebhookToken()`).

```php
$result = $client->ingest->custom(
    $orgId,
    [
        'queueName' => 'custom_events',
        'eventType' => 'custom.event',
        'payload' => ['data' => 'value'],
    ],
    ['webhookToken' => $webhookToken],
);
// $result->jobId, $result->queueName, $result->status
```

### Inbound Webhook Log

```php
$log = $client->ingest->listDeliveries([
    'status' => 'created',          // 'created' or 'duplicate'
    'since' => new DateTimeImmutable('-1 hour'), // RFC 3339 string or DateTimeInterface
    'queue' => 'custom_events',     // only entries whose job went to this queue
    'limit' => 50,                  // 1-100, default 50
    'offset' => 0,
]);

foreach ($log->deliveries as $delivery) {
    // InboundWebhookDelivery: id, provider, eventType, matchedQueue, jobId, status, createdAt
    echo "{$delivery->createdAt} {$delivery->eventType} -> {$delivery->jobId}\n";
}
```

`GET /webhooks/deliveries` lists the custom webhook requests the API accepted,
newest first, without payloads or signatures. It is organization-wide, so a
queue-scoped API key gets an `AuthorizationError` (403). `jobId` and `status`
are null for entries recorded before backend 0.1.122.

### GitHub and Stripe

The API has no `/webhooks/{org_id}/github` or `/stripe` route. `ingest->github()` and
`ingest->stripe()` are deprecated and throw `Spooled\Errors\UnsupportedOperationError`
without a network call. Verify the provider's signature in your own endpoint with
`validateGitHubSignature()` / `validateStripeSignature()` and forward the event with
`ingest->custom()`.

## Methods the API does not support

These methods are kept so existing code fails with an explanation instead of a 404.
Each is deprecated and throws `Spooled\Errors\UnsupportedOperationError` (a
`SpooledError` with `errorCode` `UNSUPPORTED_OPERATION`) before any request is made.

| Method | Why |
|---|---|
| `auth->requestPasswordReset()`, `confirmPasswordReset()`, `changePassword()` | There is no password authentication |
| `organizations->inviteMember()`, `updateMemberRole()` | Members are API keys; use `apiKeys->create()` / `update()` |
| `organizations->clearWebhookToken()` | The route always answers 422; use `regenerateWebhookToken()` |
| `admin->getConfig()`, `updateConfig()`, `runMaintenance()` | No such admin routes |
| `ingest->github()`, `ingest->stripe()` | Removed server-side; use `ingest->custom()` |
