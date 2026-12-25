# Changelog

All notable changes to the Spooled PHP SDK will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.9.2] - 2026-12-25
### Fixed

- A worker that waits for the API to acknowledge a finished job now knows when the lease really
  ends: one lease length after the claim or the last renewal. It counted from the end of the
  handler, and the pauses between the client's own retries could jump over that end, so the last
  attempt came too late and the job ran a second time although the API was back before.
- A `heartbeatFraction` close to 1 no longer costs the lease. It is still accepted, but anything
  above 0.9 counts as 0.9, and the renewal starts at least two seconds before the lease ends (a
  fifth of a lease under 10 seconds). It was planned so late that it was never sent: every handler
  longer than that was stopped with "Lease lost", and the job ran again.

## [1.9.1] - 2026-12-24
### Fixed

- A result that the API refuses (invalid, too large, or one it cannot store) now fails the job
  with the reason. The job stayed `processing` until its lease ended and then ran again, to the
  same end.
- The WebSocket client no longer takes the time a slow message handler needs for silence of the
  server. It closed a healthy connection after such a handler.
- `disconnect()` inside a `connected` or `reconnecting` handler ends the connection. `connect()`
  hung after it, or connected again.
- An attempt to open a WebSocket ends after 30 seconds without an answer to the handshake. It
  waited for ever for a server that accepts connections and says nothing.

## [1.9.0] - 2026-12-24
### Upgrading

- A worker no longer runs a job whose claim was answered after `stop()`: it gives
  it back to the queue. On a server older than 0.1.134, which cannot do that, the
  job waits for the end of its lease and counts a retry.
- `FailureText::MAX_LENGTH` is now 4096 and counts bytes, not characters. A long
  text of non-ASCII characters is therefore cut earlier than before, at what the
  API stores.
- `workers->list()` still returns at most 100 workers per call. From API 0.1.135
  ask for the others with `offset` while `hasMore` is true.

### Added

- `jobs->release()` and the gRPC `queue->release()`: give a claimed job back
  without running it, with no retry counted (API 0.1.134 or later).
- `WorkerList::$hasMore` for paging the worker list.
- `WebhookEvent::WORKFLOW_CANCELLED` and `Schedule::$lastRunStatus` (API 0.1.135).
- `Job::wasSent()` and `Schedule::wasSent()` tell whether a value such as the
  payload of a listed job, or `maxRetries` after `create()`, was in the API's
  answer or is a default.

### Changed

- At a stop the worker gives back the jobs it has claimed and not begun.

### Fixed

- A failure message is cut at 4096 bytes, without splitting a character, instead
  of at 2048 characters.
- The documentation said that worker ids are shared by all customers; since API
  0.1.134 they belong to your organization.

## [1.8.0] - 2026-12-24

### Security

- **An id can no longer send a call to another endpoint.** Ids went into the URL
  as they were, so an application that passed on an id from its own users could
  be made to call anything its key may call:
  `$client->jobs->cancel('../queues/orders?delete_jobs=true#')` deleted a queue
  with its jobs. Every method that takes an id now checks it before a request
  leaves. An id that is empty, is `.` or `..`, or contains a slash, a backslash,
  `?`, `#`, `%` or a control character is refused with a `ValidationError` (code
  `INVALID_PATH_PARAMETER`); no id the API issues looks like that. Queue names
  are escaped instead, so every existing name still works; only an empty name,
  `.` and `..` are refused.
- **Redirects are not followed.** The admin key (`X-Admin-Key`), an
  `X-Webhook-Token` and your own `ClientOptions::$headers` were sent on to the
  host a redirect named. A 301 or 302 also turned a POST into a GET, so
  `jobs->create()` returned `created: true` and no job existed. A redirect is
  now a `SpooledError` (code `REDIRECT`) that names the target. If your `baseUrl`
  redirects, for example from `http://` to `https://`, set it to the final
  address.
- **`validateGitHubSignature()` and `validateStripeSignature()` refuse an empty
  secret.** With an environment variable that was not set, everybody could sign a
  request that passed the check.
- **The gRPC client does not send the key of your own server to Spooled Cloud.** With
  only `baseUrl` set, `$client->grpc()` connected to `grpc.spooled.cloud` and
  presented the API key there. It now throws until `grpcAddress` is set. A key that
  is sent without TLS to another machine is logged as a warning.

### Added

- `admin->createOrganization()`, `createApiKey()`, `resetUsage()` and
  `listPlans()`; `billing->createCheckout()`;
  `organizations->startBillingEmailVerification()` and `verifyBillingEmail()`.
- `auth->emailStart()` takes the Cloudflare Turnstile token that a server with a
  Turnstile secret asks for.
- `ApiKeyList::$hasMore`: a list has at most 100 keys, and nothing said that more
  exist. Also `ApiKey::$rateLimit`, `Queue::$rateLimit` and
  `ScheduleHistoryEntry::$jobStatus`; `$duration` there is filled in.
- **`$event['name']` in the callbacks of `realtime()->subscribe*()`:** `job.failed`,
  `job.completed` and so on, whichever transport is in use. The event also has the raw
  message under `envelope` on both.

### Deprecated

- **`$event['type']` in those callbacks when the connection is a WebSocket** (that is,
  with `ratchet/pawl` installed). It is `JobFailed` there, against the documentation,
  and stays so in 1.x: code that compares with it goes on working. Compare
  `$event['name']` with `job.failed` instead. In 2.0 `type` is the same as `name`, and
  the API's pings no longer reach these callbacks.
- **`nyholm/psr7` arrives through this package for the last time.** The SDK does not
  use it. If your application does, require it yourself:
  `composer require nyholm/psr7`. It goes in 2.0.

### Changed

- **Guzzle 8 and protobuf 5 are allowed** (`guzzlehttp/guzzle` `^8.8.1`,
  `google/protobuf` `^5.34`). Guzzle 7 and protobuf 4.33 keep working. Composer
  may now install the new majors; if your own code uses Guzzle, read its
  [upgrade guide](https://github.com/guzzle/guzzle/blob/8.0/UPGRADING.md), or
  require `guzzlehttp/guzzle:^7.19.1` to stay.
- **`guzzlehttp/guzzle` must be 7.19.1 or newer** (was 7.12.1) and
  `guzzlehttp/psr7` 2.13.4 or newer, because older releases have published
  security advisories.
- `ratchet/pawl` (WebSocket) does not work with Guzzle 8 yet. See the README if
  Composer refuses to add it.
- **`Retry-After` is waited for in full, also on a 503.** It was cut at
  `RetryConfig::$maxDelay` (the early attempt is refused again) and ignored on a
  503. When all waits of a call would exceed `maxDelay * maxRetries`, the error
  is thrown at once; `RateLimitError` and now also `ServerError` carry the wait
  in `$retryAfter`. `complete`, `fail` and heartbeats still wait at most
  `maxDelay`, because they must arrive before the lease ends. A worker whose claim
  was rate limited waits as long as the server asked, at most 30 seconds.
- **A 2xx answer that is not the API's JSON is an error.** A login page or an
  empty answer from a proxy gave a `CreateJobResult` with `created: true` and an
  empty id, a `Job` that was "pending", a worker without an id. It is now a
  `SpooledError` with code `INVALID_RESPONSE`.
- **A refused realtime stream ends with an error.** With a revoked key, an expired
  token or a queue outside the key's scope, `SseClient::listen()` and the
  `realtime()->subscribe*()` calls retried forever without a word. A 401, 403 or
  404 of the API now goes to the `error` handler, or is thrown when none is
  registered. The WebSocket client does the same, and asks for a new token once
  after a 401. A status that a proxy sends while the API restarts ends nothing.
- **The WebSocket client has no last reconnect attempt any more.** Since 1.6.0 it
  stopped after 10 connections in a row that the server accepted and closed at
  once, so an outage of a few minutes ended it for good. It keeps trying, with at
  most 30 seconds between attempts, until `disconnect()`.
- **`maxRetries` and `timeoutSeconds` of a job in `bulkEnqueue()` take effect.** They
  were always documented and always dropped, so these jobs got the default of the
  batch, or 3 retries and 300 seconds. Now they retry as often as they say. The API
  takes both only for a whole batch, so jobs that differ in them are sent in one
  request per combination, and each request counts against the rate limit. All
  requests are checked before the first one leaves. If a later one fails, the call
  returns what was created in `$succeeded` and the rest in `$failed`; `mayExist` marks
  a job whose answer was lost. A value the API does not take is still
  ignored, and now logged.
- **Integers beyond `PHP_INT_MAX` in a payload or result arrive as strings.**
  They became floats and lost digits.

### Fixed

- **A burst of rate-limited calls or a short outage no longer costs finished
  jobs.** A 429 counted as an outage, and an open circuit breaker also refused
  `complete`, `fail` and heartbeats, so a finished job was never acknowledged and
  ran again. A 429 no longer counts, and those four calls pass an open breaker.
- **A call whose answer was lost is not reported as a failure.** When the
  connection dropped after the API had completed a job, the retry got `409 Job is
  already completed` and `jobs->complete()` threw. The same happened to `fail`,
  to `jobs->cancel()` (409) and to every `delete()` (404). The outcome of the
  first attempt now counts.
- **A proxy that answers for the API while it restarts no longer costs a result.**
  `404 page not found` from a router without a backend counted as "this job does
  not exist": `complete` and `fail` gave up at once, a running handler lost its
  lease, and the job ran again. Such answers are now repeated like a 502, by
  GET, PUT and DELETE calls too. The new `SpooledError::isForeignAnswer()` tells them from the
  API's own answers. The class of the error still follows the status.
- **`jobs->create()` cannot create two jobs when a connection breaks.** cURL sends a
  request again on its own when a kept-alive connection closes without an answer, so
  a server that was killed at that moment could get the job twice, and the call
  reported success. Calls that must not run twice (`create()` without an
  `idempotencyKey`, `bulkEnqueue()`, `schedules->trigger()`, new keys and tokens) now
  use a new connection. That costs one connection set-up per call; with an
  `idempotencyKey`, `create()` goes over the open connection as before.
- **`schedules->update($id, ['enabled' => false])` switches the schedule off.** The
  documented way did nothing and reported no error; `paused` neither. Both also
  work on `create()`.
- **`bulkEnqueue()` keeps `scheduledFor` of each job.** It was dropped, and the job ran
  at once.
- **Arguments the API has no field for are reported.** `metadata` and
  `dependencies` on `jobs->create()`, and `tags`, `expiresAt` or another `queue` on
  a job of a batch were dropped in silence; a job with `dependencies` ran before
  its parent. They still do nothing, but are now logged and raised as a PHP
  deprecation.
- **`apiKeys->regenerate()` does not lose the new key.** When the old key could not
  be deleted, the new one was thrown away with the error, and both stayed active.
  The error is now a `KeyRotationError` with `getNewKey()`.
- **`validateStripeSignature()` accepts deliveries while a secret is being rolled.**
  Stripe then sends one signature per active secret, and only the last one was
  compared.
- **gRPC calls have a deadline.** They could block for ever when the network dropped
  packets. `$client->grpc()` uses `requestTimeout` (at least 5 seconds), a standalone
  client 30 seconds; `GrpcOptions(timeout: 0.0)` switches it off.
- `waitForReady()` connects, waits and throws when the deadline passes. It never
  contacted the server and succeeded for a dead address. It also takes any
  `DateTimeInterface`.
- `grpcAddress: 'localhost:50051'` works without `GrpcOptions`. It was always dialed with
  TLS; now a server on localhost is asked first, and one without TLS is called without.
  A local server with TLS and your own root certificates works as before.
- gRPC `enqueue()` sends `tags` and `scheduledFor`, and refuses a payload that is not a
  JSON object; a text payload arrived empty. `getJob()` and `dequeue()` return every
  field of the job, `getStats()` also `scheduled`, `total` and `maxAgeMs`.
- `$client->grpc()` can be called again after it failed, and follows new options. A
  standalone client's `$queue` and `$workers` work without `waitForReady()`.
- `workers->heartbeat($id)` works without further arguments.
- `admin->listJobs()` takes the filters of `jobs->list()`; a list of statuses or a
  date was not applied, and `hasMore` was always false.
- `admin->setOrganizationLimits()` takes camelCase names, and `[]` resets the limits.
- The worker returned by `workers->register()` has the hostname and the capacity it
  was registered with, not an empty name and 0.
- `DateTimeInterface` values work wherever the docs show them (`scheduledAt`,
  `expiresAt`, bulk items). They were sent as a dump of the PHP object, and the
  request failed.
- A path in `baseUrl` (`https://example.com/spooled`) is kept without a slash at
  the end too, an `/api/v1` at its end is not doubled, whitespace around `baseUrl`
  is trimmed, and `ClientOptions::with(['baseUrl' => ...])` moves the derived
  `wsUrl` along. It kept the old one, so a WebSocket to a staging server connected to production.
- An error answer of another shape (`{"error": {...}}`, a numeric `code`, `details`
  as text) keeps its HTTP status. It surfaced as `NetworkError: Unexpected error`.
- A connect timeout that newer cURL versions word differently is a `TimeoutError`.
- **SSE streams no longer drop out whenever a queue is quiet.** A pause of 5
  seconds without an event counted as a broken connection. The client then waited
  up to 30 seconds before it connected again, and every event in between was lost:
  on a quiet queue, most of them. This is the default transport, used unless
  `ratchet/pawl` is installed.
- The WebSocket client notices a connection that died silently (no message for 90
  seconds; the API pings every 30) and reconnects.
- WebSocket subscriptions are also applied in the client. The server sends every
  event of the organization until it has read the first subscription, and again
  after the last one was removed.
- `disconnect()` also cancels a planned reconnect and a connection that is just
  being opened. `connect()` could end up with two connections, and `disconnect()`
  could take up to 30 seconds to return.
- A connection that fails is reported to the SSE client's `error` handler, and an
  API that is down when `connect()` or `listen()` is called is retried.
- `job.status` and `job.status_changed` name the same event on both transports.
- **A worker keeps the result of a finished job through a restart of the API.** It
  gave up on `complete` after about 7 seconds and moved on; the job ran again
  after its lease, or went to the dead-letter queue although it had succeeded. It
  now sends the acknowledgement until the API answers or the lease is over (after
  `stop()`: until `shutdownTimeout`), and stays online meanwhile. When the API accepts
  other calls and fails this one for a minute, the worker emits `error` and goes on.
- **A completed job is no longer reported as an `error`** when the API had
  recorded the completion and only its answer was lost.
- **A value given to `JobContext::setResult()` is stored** when the handler
  returns nothing. It was ignored, and the job completed without a result.
- **A handler that catches everything no longer escapes its timeouts.** After
  `catch (\Throwable)` had swallowed the job timeout, neither the job timeout nor
  `shutdownTimeout` was enforced again, and the job was completed. It is now
  failed with `Job timeout exceeded`, and the shutdown timeout still applies.
- **A worker that uses an access token renews leases with the current one.** After
  `SpooledClient::setAccessToken()` it claimed with the new token and renewed with
  the old one, so every job longer than half a lease was aborted. `realtime()` and
  `getOptions()` use the new token too.
- A NUL character in an exception message or a result (PHP puts one into the name
  of an anonymous class) no longer keeps the job from being failed or completed.
- `WorkerConfig` refuses an empty `queueName`, a `concurrency` below 1 and a
  `leaseDuration` outside 5 to 3600 seconds. With these the worker started and
  got an error on every claim, or never claimed. A `pollInterval` of 0 waits
  100 ms between empty polls instead of polling without a pause.
- An empty `metadata` or `settings` array is sent as `{}`, not `[]`.
- **All examples run.** Three stopped with a fatal error, one printed an empty job
  id, and Ctrl+C did not end the realtime one. They and
  `scripts/test-production.php` have no default address any more: set `BASE_URL`.
- `docs/resources.md` shows calls that work: `queues->pause()` with a reason,
  `schedules->trigger()`, `jobs->batchStatus()`, `jobs->boostPriority()` (it sets the
  priority) and `admin->createApiKey()`.
- The package that Composer downloads has no tests, examples, scripts and CI files.
- `WorkerState`, `WorkerEvent`, `ActiveJob`, `DlqOperations`,
  `WorkflowJobsSubResource`, `GrpcQueueResource` and `GrpcWorkersResource` can be
  autoloaded. Each lived in another class's file, so naming one first gave
  "Class not found".

## [1.7.0] - 2026-11-16

Fixes from testing the published 1.6.0 against production, and a webhook
signature check. One change affects code that reads
`ValidationError::getFieldErrors()`; read "Changed" before upgrading.

### Changed

- **`ValidationError::getFieldErrors()` now returns `field => [message, ...]`
  instead of the raw `details` list** (`[{field, message, code}, ...]`). The
  README's `foreach (getFieldErrors() as $field => $errors)` printed numeric
  keys and failed on `implode()` with the old shape. An entry without a field
  is grouped under `''`, and the `details.fields` map form is still accepted.
  This breaks code that indexed the old list (`$errors[0]['field']`): use the
  new `getDetails()` for the raw `[{field, message, code}, ...]` list (it is
  also still in the public `$details` property).

### Fixed

- **Every worker example used a worker id another customer could own.** Worker
  ids are one namespace across all Spooled organizations, so the README's
  `my-queue-worker-01` and `fast-jobs-worker-01`, `docs/workers.md`'s
  `emails-worker-01` and Supervisor `spooled-worker-%(process_num)02d`,
  `docs/resources.md`'s `worker-1` and `billing-worker-01`, `docs/grpc.md` and
  `examples/worker-example.php` failed on first run with `409`
  (`ConflictError`, "This worker_id cannot be used"). They now omit the id (the
  server generates one) or show how to build one unique to you, and the
  `workerId` docblocks say ids are global. The worker itself already sent no id
  when none was configured.
- **The README realtime example never got past its first subscription.**
  `SpooledRealtime::subscribeToQueue()` (like `subscribe()` and
  `subscribeToJob()`) blocks until `stop()`, so the lines after it never ran.
  The README now chains subscriptions on `sse()` and calls `listen()`, ending
  with `stop()` from a callback or a signal handler, and the docblocks say the
  methods block.
- The README and `docs/GETTING_STARTED.md` Quick Start were missing
  `require __DIR__ . '/vendor/autoload.php';` (`Class "Spooled\SpooledClient"
  not found` when run as written).
- Requirements now say that `SpooledWorker::start()` throws without `ext-pcntl`
  and `ext-posix`, that WebSocket realtime needs `composer require
  ratchet/pawl`, and that gRPC needs `pecl install grpc protobuf` only: the
  `grpc/grpc` and `google/protobuf` packages are already dependencies, so the
  README no longer tells you to require them (and `composer.json` no longer
  lists them under `suggest`).
- Removed `test-results.json`, a local test-run output committed with 1.0.0,
  and ignored it.

### Added

- `Spooled\Webhooks\Signature::verify($secret, $timestampHeader,
  $signatureHeader, $body, $toleranceSeconds = 300)` checks
  `X-Spooled-Signature` (`sha256=` + hex HMAC-SHA256 of `"{timestamp}.{body}"`)
  and the `X-Spooled-Timestamp` age, comparing in constant time.
  `Signature::sign()` computes the header for tests.
- `ValidationError::getDetails()`.

## [1.6.0] - 2026-10-16

The worker stores what a handler returns as the job result, a lost lease over
gRPC has its own exception, and the WebSocket client stops reconnecting to a
server that keeps closing it. One change affects code that reads job results;
read "Changed" before upgrading.

### Changed

- **Behavior change: `SpooledWorker` sends a scalar handler return value as the
  job result itself.** A handler that returned a string, integer, float or bool
  used to have it wrapped as `{"result": value}`, so a handler that returned
  `"done"` produced the result `{"result": "done"}`. The result is now `"done"`.
  Arrays and objects are sent as before, and `null` is still stored as no result.
  Code that reads `result.result` for a scalar return must read `result`. The
  `job:completed` event carries the same value in its `result` field. A value
  that `json_encode` cannot represent (`NAN`, `INF`, a resource, invalid UTF-8)
  now fails the job with a message that starts with `Job result cannot be
  JSON-encoded`, instead of leaving it processing until the lease expires.

### Added

- `Spooled\Grpc\LeaseLostException`, thrown by the gRPC `complete`, `fail` and
  `renewLease` calls when the worker no longer holds the lease
  (`FAILED_PRECONDITION` with the message "Lease expired", or the message saying
  that `lease_id` does not match the job's current lease). It extends
  `RuntimeException`, the type these calls always threw, so existing
  `catch (RuntimeException)` blocks still catch it, and its `errorCode` is
  `LEASE_EXPIRED`, the code REST uses for the same case. The exception code and
  message are unchanged (gRPC status 9). Any other failed precondition, such as
  "Job is already completed", is still a plain `RuntimeException`.
- A `wsTokenProvider` passed to `SpooledRealtime` may accept an optional `bool`.
  The client passes `true` after a close 1008, which asks the provider to drop a
  cached JWT and log in again. Providers that take no argument are called as
  before.

### Fixed

- **The WebSocket client no longer reconnects forever after the server accepts
  the connection and closes it at once.** The reconnect backoff was reset whenever
  a socket opened, so a server that accepted the upgrade and then closed it (close
  1011 when the event channel cannot be opened) was retried for as long as the
  process ran. Only a connection that stayed open for 30 seconds now resets the
  budget. Connections that open and close before that count toward a ceiling of 10
  in a row, after which the client stops and emits an `error` event. Connect
  failures, where the socket never opens because the server is down, are not
  counted: the client keeps backing off and reconnects when the server is back,
  however long the outage lasts.
- **A close 1008 logs in again once with the API key before the client gives
  up.** The server uses 1008 when the access token expired or was revoked.
  `SpooledClient::realtime()` now drops its cached JWT and logs in again, and the
  client presents the new token once. It stops if that token is rejected too
  before the socket has stayed up, or if the provider returns the token the server
  already rejected. A JWT that you supplied yourself is not replaced.
- **`disconnect()` after a stable connection resets the attempt budget.**
  `disconnect()` clears the running flag before the socket closes, so the close
  handler never refilled the counter, and the next `connect()` on the same client
  could give up after one more drop. A connection that was open for 30 seconds or
  longer now resets the budget when you disconnect; one that closed sooner keeps
  its count.

## [1.5.0] - 2026-10-15

Workflow job timeouts are typed in both directions, in seconds. Everything is
additive: the new constructor arguments are optional and trailing, so existing
calls and responses work as before.

### Added

- `WorkflowJob::$timeoutSeconds`. `GET /workflows/{id}` reports each job's
  timeout as `timeout_ms`, which `WorkflowJob` dropped. It is now the API's
  `timeout_ms` converted to whole seconds (rounded down, never below 1), or
  `null` when the API omits it.
- `WorkflowJobDefinition::$timeoutSeconds`, sent as `timeout_seconds`. A step
  created through the definition had no way to set its timeout and always got the
  queue default; `null` still leaves the field out, so the default applies.

## [1.4.0] - 2026-10-12

Brings the SDK in line with backend 0.1.122: the gRPC stubs match the current
proto, and the newer REST features have typed methods and fields. All changes
are additive. Existing calls keep working, and responses parse as before.

### Fixed

- **gRPC `fail(['retry' => false])` dead-letters the job again.** The backend made
  `FailRequest.retry` an `optional bool` (field 4): omitted means "retry per
  `max_retries`", `false` means "dead-letter now". The checked-in stubs still had
  a plain proto3 bool, which never serializes `false`, so the server retried the
  job instead. The message classes are regenerated from
  `spooled-backend/proto/spooled.proto` (libprotoc 36.2, proto SHA-256
  `f2b5844b505e0f9c76a58ec281d98c4f062bf0f1f7c0cfdb5c834e6c64977bc3`). The
  service clients are unchanged because no RPC changed. A unit test checks the
  serialized bytes. Against production, a job with `max_retries` 3 dead-lettered
  on the first `fail` with `retry => false`. The default (no `retry`) still
  retries.
- `JobList::hasMore` now follows the API's `X-Has-More` header for `jobs->list()`
  and `jobs->dlq->list()`. Before, it guessed from whether the page was full,
  which reported one extra (empty) page whenever the last page was exactly full.
  The guess is still used when the header is missing.
- `X-RateLimit-*` response headers are no longer dropped on success (see Added).
- The live test scripts match the current API. `scripts/test-local.php` and
  `scripts/test-production.php` failed 10 of 129 tests against production. Now
  134 of 144 pass, with 0 failures and 10 skipped by design. The scripts now:
  - send the claimed job's `leaseId` on every complete, fail and heartbeat (REST
    and gRPC);
  - accept `sp_live_`/`sp_test_` keys;
  - treat `/metrics` as protected by the operator token;
  - read a job back before checking its payload.
- `scripts/test-local.php` is safe to run against a real organization:
  - Tests with side effects outside the suite's own `test-` queues need
    `RUN_UNSAFE_TESTS=1`, and `test-production` forces that off. These tests
    are organization sign-up, an email login start, a billing portal session
    and regenerating the inbound webhook token.
  - The clean-ups only touch what a run of the suite created, recognised by
    the run prefix `test-<unix time>-<8 hex>-`. Before, the schedule and
    workflow tests first deleted up to 100 schedules and cancelled up to 100
    unfinished workflows of the whole organization, whatever their name. Now
    a schedule is deleted only when its name and its queue carry a run
    prefix, and a workflow is cancelled only when its name does. The start-up
    cleanup cancels only jobs in queues with a run prefix, so a queue of the
    organization named `test-...` is no longer touched either. The helpers
    are in `scripts/lib/suite-cleanup.php` and have unit tests.
  - The banner no longer prints part of the API key.
- `scripts/test-production.php` prints output on Windows. It relayed the
  child's output with `stream_select()` on pipes, which never returns data there.
- `scripts/generate-grpc.php` keeps the generated `Spooled\V1` namespace. It
  rewrote the namespace to `Spooled\Grpc\Stubs`, which broke the composer
  autoload. The script also works on Windows, has a `--messages-only` mode, and
  prints the `protoc` version and the proto SHA-256.

### Added

- `jobs->list()` filters, typed and documented:
  - `status` as one value, a comma list, or a PHP list of strings or `JobStatus`
    cases (sent in the comma form);
  - `q` (search text);
  - `jobType`;
  - `createdAfter` and `createdBefore`, as an RFC 3339 string or a
    `DateTimeInterface`.
- `jobs->history($jobId, ['order' => 'asc'|'desc', 'limit', 'offset'])` reads
  `GET /jobs/{id}/history`. It returns `JobHistoryList` (`events`, `hasMore`).
  Each `JobHistoryEvent` has `id`, `jobId`, `eventType`, `workerId`, `details`
  and `createdAt`.
- `Worker::$jobsProcessed` and `Worker::$jobsFailed` come from
  `GET /workers` and `GET /workers/{id}`.
- `Webhook::$format` can be `json`, `slack`, `discord` or `teams`. New enums for
  building requests: `Spooled\Types\WebhookFormat`, and
  `Spooled\Types\WebhookEvent` with all 14 event names, including
  `job.deadlettered`, `job.retried`, `workflow.completed` and
  `workflow.failed`. `webhooks->create()`/`update()` accept the cases or plain
  strings.
- `ingest->listDeliveries(['status', 'since', 'queue', 'limit', 'offset'])` reads
  the inbound webhook log, `GET /webhooks/deliveries`. It returns
  `InboundWebhookDeliveryList` of `InboundWebhookDelivery`.
- `SpooledClient::getLastRateLimit()` returns a `Spooled\Types\RateLimitInfo`
  with `limit`, `remaining`, `reset` (Unix seconds), `scope` and `retryAfter`.
  The values come from the most recent response that carried `X-RateLimit-*`.
  `HttpClient::getLastResponseHeaders()` and `getLastResponseHeader()` expose
  the headers of the most recent response.
- `RateLimitError::$scope` (`X-RateLimit-Scope`) and
  `RateLimitError::getRateLimitInfo()`.
- gRPC `workers->register()` sends the optional stable `workerId` (proto
  field 7). Registering again with the same id updates that worker. It also
  accepts `maxConcurrency` as well as `concurrency`.
- `QueueStats::$deadletter` and `QueueStats::$maxJobAgeSeconds` map the API's
  `deadletter_jobs` and `max_job_age_seconds`.

### Deprecated

- **`$event['type']` in those callbacks when the connection is a WebSocket** (that is,
  with `ratchet/pawl` installed). It is `JobFailed` there, against the documentation,
  and stays so in 1.x: code that compares with it goes on working. Compare
  `$event['name']` with `job.failed` instead. In 2.0 `type` is the same as `name`, and
  the API's pings no longer reach these callbacks.
These fields have no API counterpart. They are kept for compatibility:

- `QueueStats::$total`, `$cancelled`, `$scheduled` and `$throughput` are always
  0.
- `Job::$scheduleId` and `Job::$workerName` are always null.

### Documentation

- The README said the API sends `Retry-After` only and no `X-RateLimit-*`
  headers. In fact it sends `X-RateLimit-Limit`, `X-RateLimit-Remaining`,
  `X-RateLimit-Reset` and `X-RateLimit-Scope` on its responses.
- `leaseId` is required for `jobs->complete()`, `fail()` and `heartbeat()`. The
  API answers 422 without it, and gRPC complete and fail answer
  `INVALID_ARGUMENT`. Docblocks and examples used to say it was optional.
- gRPC payloads and results are `google.protobuf.Struct`: they must be JSON
  objects, and integers beyond 2^53 lose precision. REST keeps both.
- The README realtime example reads the snake_case SSE event keys (`job_id`).
- New response values from the server parse without errors: job and worker
  statuses, plan tiers, webhook events and formats, and history event types are
  plain strings. A test covers this.

## [1.3.0] - 2026-10-10

A behaviour release: the worker now drains on stop, keeps itself alive during
long jobs, and enforces job timeouts; the HTTP client retries what it safely can;
methods for routes the API does not have now fail loudly.

### Changed (behaviour)

- **`SpooledWorker::stop()` only requests the stop and returns at once.** It used
  to mark the running job cancelled and wait for it from inside the signal
  handler, which runs on top of that very handler, so the wait could never see the
  job finish: the worker froze for `shutdownTimeout`, the job then finished its
  side effects, and its `complete` was dropped, so the lease expired and the job
  ran again. Now the running job finishes and is acknowledged (`complete`, or
  `fail` if it threw), no further job is claimed, the worker deregisters last and
  `start()` returns. A handler still running `shutdownTimeout` ms after `stop()`
  is aborted and its job failed with `Worker shutdown timeout`.
  `JobContext::isCancelled()` turns true once a stop is requested.
- **Each poll claims one job, not `min(concurrency, 10)`.** Handlers run serially,
  so the extra claimed jobs sat on leases that expired while earlier handlers ran;
  their renewals then failed with `409 LEASE_EXPIRED` and aborted the handler
  mid-run. `concurrency` is the advertised capacity only (see docs/workers.md).
  Should a claim ever return several jobs, the renewal process keeps the waiting
  ones alive.
- **Worker acks and heartbeats are retried** (network errors, timeouts, 5xx;
  bounded by `RetryConfig`): `jobs->complete()`, `fail()`, `heartbeat()` and
  `workers->heartbeat()`. A `complete` whose first attempt landed is answered
  `409 Job is already completed`.
- **Network errors and timeouts are retried** for GET/PUT/DELETE. They never were:
  the client wrapped them in `NetworkError`/`TimeoutError` (status 0) before the
  retry handler looked, and only HTTP statuses were considered. `jobs->create()`
  is retried only when an `idempotencyKey` is set, since a lost response would
  otherwise create the job twice.
- **`$client->realtime()` no longer replaces the REST bearer.** It exchanged the
  API key for a 24 h JWT and set it on the shared HTTP client, so every REST call
  returned 401 once that JWT expired, and SSE/WS reconnects kept sending it.
  Realtime now owns its credentials: SSE sends the API key (or a JWT you set), the
  WebSocket gets a JWT minted lazily and refreshed before expiry and on every
  reconnect. `realtime()` makes no request until a transport connects. The
  WebSocket client also no longer logs its URL (it carries the token).
- `JobList::hasMore` compares the row count with the requested page size (default
  50, clamped to 100). `GET /jobs` is a bare array, so it was `true` only for
  exactly 100 rows.
- A top-level empty request body is sent as `{}` (was `[]`), floats keep their
  fraction (`1.0`), and a body that cannot be JSON-encoded throws
  `InvalidArgumentException` immediately instead of surfacing as a network error.

### Fixed

- **The renewal process now sends the worker heartbeat.** A handler running over
  two minutes got a healthy worker marked offline and its jobs released (or
  dead-lettered at max retries) while the lease was being renewed.
- **The job's `timeout_seconds` is enforced.** A handler past it is aborted
  (`Spooled\Worker\JobTimeoutError`, an `Error` so `catch (\Exception)` cannot
  swallow it), the job is failed with `Job timeout exceeded`, and `job:timeout`
  is emitted. The renewal process stops extending the lease shortly after the
  deadline.
- **Failure text is always accepted.** `jobs->fail()` and the worker send
  `Job failed` for an empty message and cut one longer than 2048 characters on a
  character boundary (invalid UTF-8 is scrubbed). The API rejected both with a 400,
  leaving the job `processing` until its lease expired and losing the error.
- **Quota 429s (`QUOTA_EXCEEDED`) are not retried and do not trip the circuit
  breaker** (`RateLimitError::isQuotaExceeded()`). They used to be retried with
  long sleeps, and enough enqueue quota errors opened the breaker and blocked
  `complete`/`fail`.
- **DLQ `retry()`/`purge()`/`list()` and `bulkEnqueue()` map `queue` to
  `queueName`**, as `create`/`list`/`claim` already did. The API ignores unknown
  keys, so `dlq->purge(['queue' => 'x', 'confirm' => true])` purged the dead-letter
  queue of EVERY queue. `bulkEnqueue([...jobs])` now takes the queue from the jobs
  (all must name the same one) or throws, instead of always failing validation.
- gRPC `fail()` retries by default (`retry` unset sent `false`, which dead-letters
  on the first failure); only an explicit `retry => false` does that.
- gRPC `enqueue()` parses an ISO-8601 `scheduledAt` string (it was cast with
  `(int)`, scheduling 1970, so the job ran at once).
- `SseClient` no longer spins at 100% CPU between events (the read timeout was 0),
  waits for a connection to prove stable before resetting its reconnect backoff,
  reconnects after 60 s of silence, and `stop()` interrupts a backoff sleep.
- The worker polls in short slices and dispatches pending signals, so `stop()` from
  a `pcntl_signal` handler is noticed without `pcntl_async_signals(true)`.
- The lease renewal process runs in its own process group, so SIGTERM/SIGINT sent
  to the whole worker group (Supervisor `stopasgroup`, Ctrl-C) no longer kills
  lease renewal while the job drains.

### Deprecated (now throw `Spooled\Errors\UnsupportedOperationError`)

These called routes the API does not have and always failed with 404/405 (or 422).
They keep their signature, are marked `@deprecated`, and throw before any request:

- `auth->requestPasswordReset()`, `confirmPasswordReset()`, `changePassword()`
- `organizations->inviteMember()`, `updateMemberRole()`, `clearWebhookToken()`
- `admin->getConfig()`, `updateConfig()`, `runMaintenance()`
- `ingest->github()`, `ingest->stripe()` (verify the signature yourself and forward
  with `ingest->custom()`; `validateGitHubSignature()` etc. still work)

README and docs examples for these were corrected.

### Added

- `Spooled\Errors\UnsupportedOperationError`, `Spooled\Worker\JobTimeoutError`,
  `Spooled\Worker\ShutdownTimeoutError`, `RateLimitError::isQuotaExceeded()`,
  the `job:timeout` worker event.

## [1.2.3] - 2026-09-26

### Fixed

- **SSE events never reached subscribers.** Found by running the client against
  the production API: `SseClient` read the streaming body in 1 KB blocks, and on
  Guzzle's streaming body that read waits until a full kilobyte has arrived. After
  the first small frame nothing surfaced until enough later events queued up, so
  in practice callbacks never fired. The client now reads line by line and
  dispatches each event as soon as its blank line arrives, and `stop()` takes
  effect before the next event is dispatched. Verified live: `job.created` and
  `job.completed` reach `subscribeToQueue()` callbacks.

### Added

- `SseClient` takes an optional fifth constructor argument, a preconfigured
  `GuzzleHttp\Client`, for custom transports (proxies, TLS options) and tests.

## [1.2.2] - 2026-09-26

No SDK code changes from 1.2.1. The v1.2.1 tag's release job failed on a test
that still pinned the previous version string (Packagist published 1.2.1
regardless); 1.2.2 is cut from a commit whose own release checks pass.

## [1.2.1] - 2026-09-26

### Fixed

- **SSE job and queue subscriptions never fired.** The API wraps every event
  as `{"type": "<Variant>", "data": {...}}`, and `SseClient` matched `job_id` /
  `queue_name` on that envelope, where they are not. Events are now unwrapped:
  `$event['data']` holds the event fields (`job_id`, `queue_name`, ...),
  `$event['type']` stays the SSE event name (`job.completed`), and the raw
  envelope is kept under `$event['envelope']`. With API 0.1.114+, where
  `/api/v1/events` forwards job events, `subscribeToJob()` and
  `subscribeToQueue()` callbacks fire.
- The SSE client tests now exercise the real parser and dispatcher and run in
  the default suite (they were regex checks in the excluded `realtime` group).

## [1.2.0] - 2026-09-10

Tracks Spooled backend `0.1.112`. A contract-parity pass: every fix below is a
place where this SDK's route, request shape, or response mapping disagreed with
what the API actually serves.

### Fixed

- `organizations->removeMember()` now calls `DELETE /api-keys/{memberId}`.
  There is no members DELETE route; GET `/organizations/{id}/members` is
  backed by active API keys, so the previous path always 404'd.
- `auth->register()` now calls `POST /auth/signup/complete` and returns
  `CompleteSignupResponse` (tokens plus the one-time `api_key` string). It
  previously POSTed `/auth/register`, which is not a backend route, so every
  signup 404'd and would have dropped the raw key even on success.
- `auth->emailVerify()` now returns `EmailVerifyResponse` for the tagged
  `{type: login|signup}` body. It previously mapped onto `AuthTokens`, so a
  new email left `accessToken` empty and dropped `signup_token`.
- `ingest->custom()` now returns `CustomWebhookResponse` (`jobId`, `queueName`,
  `status`). It previously returned `void`, so the created job id was dropped.
  An empty 200 still maps to null fields.
- `health->check()` now maps GET `/health` `database`/`cache` onto
  `HealthStatus::$checks`. Those booleans were previously dropped, so
  component health always read as null.
- `webhooks->retryDelivery()` now returns `RetryDeliveryResponse` (`success`,
  `message`). It previously parsed `POST /outgoing-webhooks/{id}/retry/{delivery_id}`
  as a `WebhookDelivery`, so `id` was empty and `status` was always `pending`.
- `auth->logout()` now sends the refresh token in the body. Without it the
  access token is blacklisted but `/auth/refresh` still mints a new pair, so
  logout did not end the session. The stored refresh token is used when the
  argument is omitted, matching the Node SDK.
- `auth->validate()` now maps `claims.org_id` / `api_key_id` / `queues` / `exp`
  onto `organizationId` / `apiKeyId` / `scopes` / `expiresAt`. It previously
  looked for a nested `user` and top-level `organizationId`, which the API
  never sends, so a valid token looked empty.
- `auth->me()` now returns `CurrentUserResponse` (`organizationId`, `apiKeyId`,
  `queues`, timestamps). It previously mapped GET /auth/me onto `User`, so
  `id`/`email` were always empty; the API never sends those fields.
- `ApiKey::$scopes` now maps `queues` from list/get. The API never sends
  `scopes`, so a queue-restricted key previously looked unrestricted.
- `admin->listWorkflows()` now calls `GET /workflows`. It previously requested
  `/admin/workflows`, which is not a backend route, so every list 404'd.
- `admin->listSchedules()` now calls `GET /schedules`. It previously requested
  `/admin/schedules`, which is not a backend route, so every list 404'd.
- `admin->listQueues()` now calls `GET /queues`. It previously requested
  `/admin/queues`, which is not a backend route, so every list 404'd.
- `admin->listWorkers()` / `getWorker()` now call `GET /workers` and
  `GET /workers/{id}`. They previously requested `/admin/workers`, which is
  not a backend route, so every list or get 404'd.
- `admin->listJobs()` / `getJob()` now call `GET /jobs` and `GET /jobs/{id}`.
  They previously requested `/admin/jobs`, which is not a backend route, so
  every list or get 404'd.
- `admin->cancelJob()` now sends `DELETE /jobs/{id}` and then loads the
  cancelled row. It previously POSTed `/admin/jobs/{id}/cancel`, which is not
  a backend route, so every cancel 404'd.
- `admin->deregisterWorker()` now sends `POST /workers/{id}/deregister`.
  It previously DELETEd `/admin/workers/{id}`, which is not a backend route,
  so every deregister 404'd. DELETE on the real path 405s.
- `admin->purgeQueue()` now sends `DELETE /queues/{name}?delete_jobs=true`.
  It previously POSTed `/admin/queues/{name}/purge`, which is not a backend
  route, so every purge 404'd.
- `auth->checkEmail()` now maps `available` and `signupEnabled` from
  `GET /auth/check-email`. It previously read `canRegister` (never sent) and
  defaulted it to true, so a closed signup still looked open.
- `auth->emailStart()` now maps `emailSentTo` from `POST /auth/email/start`.
  It previously dropped that field and typed `codeExpiresIn`, which the API
  never sends.
- `Organization` now reads `planTier` (`plan_tier`). It previously looked for
  `plan`, which the API never sends, so every org looked like the free plan.
- `organizations->create()` now returns `CreateOrganizationResponse` with the
  organization and the one-time initial API key. It previously returned only
  `Organization` and dropped `api_key`, so the key the API shows once was
  discarded.
- `organizations->checkSlug()` now maps `valid`, `error`, and `suggestion`
  from `GET /organizations/check-slug`. It previously looked for
  `suggestions` (plural), which the API never sends.
- `Queue` now reads `queueName` (`queue_name`). It previously looked for
  `name`, which list/get never send, so every queue looked unnamed.
- `QueueStats` now reads `pendingJobs`, `processingJobs`, `completedJobs24h`,
  `failedJobs24h`, and `avgProcessingTimeMs`. It previously looked for
  `pending`/`claimed`/`completed`/`failed`/`avgProcessingTime`, which
  `GET /queues/{name}/stats` never sends, so every count was 0.
- `Queue` now reads `defaultTimeout` and derives `paused` from `enabled` when
  `paused` is absent. List/get send those fields, so timeout was always null
  and a disabled queue looked unpaused.
- `ApiKey` now reads `isActive` and `lastUsed`. It previously looked for
  `active` and `lastUsedAt`, which list/get never send, so a revoked key
  looked active and last-used was always null.
- `WebhookDelivery` now reads `attempts` and `responseBody`. It previously
  looked for `attemptNumber`/`attempt` and `response`, which deliveries
  never send, so every delivery looked like attempt 1 with an empty body.
- `schedules->history()` now parses the raw array from
  `GET /schedules/{id}/history` and maps `errorMessage`/`startedAt`. It
  previously looked for a `history` wrapper and `error`/`executedAt`, so
  history was always empty and a run's error and time were always null.
- `webhooks->test()` now returns `TestWebhookResponse` (`success`,
  `statusCode`, `responseTimeMs`, `error`). It previously parsed the probe
  as a `WebhookDelivery`, so `success` was missing and status was always
  `pending`.
- `Job::$retryCount` now maps `attempt` from `GET /jobs` and `GET /jobs/dlq`.
  Those list bodies send `attempt`, not `retryCount`, so every listed job
  looked like it had never been retried.
- `Job::$error` and `$workerId` now map `lastError` and `assignedWorkerId`
  from `GET /jobs/{id}`. Those fields were never sent as `error`/`workerId`,
  so a failed job looked like it had no error and no worker.
- `DashboardStats` now maps `jobs.completed24h` / `failed24h` /
  `avgWaitTimeMs` / `avgProcessingTimeMs` from `GET /dashboard`. It previously
  looked for `completed_24h` / `avg_wait_time_ms` after the HTTP client had
  already camelCased those keys, so 24h counts and averages always read 0.
- `workflows->create()` now maps each job's documented `queue` alias to
  `queueName` (wire `queue_name`). The README and examples send `queue`, which
  the API ignores, so every documented create previously 422'd.
- `workflows->create()` now backfills `name` and `totalJobs` from the request.
  `POST /workflows` only returns `workflowId`/`jobIds`/`status`, so those
  fields previously read as empty and 0.
- `WebhookToken::$url` now maps `webhookUrl` from GET/POST
  `/organizations/webhook-token`. The API always sends the inbound URL; the
  SDK previously dropped it.

**Breaking:** `Webhook::$failedCount` is renamed to `Webhook::$failureCount`. The old property was mapped from a response key the API never sends, so it always read 0; the new one carries the real consecutive-failure count.
**Breaking:** `webhooks->test()` now returns `TestWebhookResponse` instead of `WebhookDelivery`. The test endpoint never sent a delivery.
**Breaking:** `webhooks->retryDelivery()` now returns `RetryDeliveryResponse` instead of `WebhookDelivery`. The retry endpoint never sent a delivery.
**Breaking:** `jobs->create()` now returns `CreateJobResult` (`id`, `created`) instead of `Job`. `POST /jobs` only sends those two fields, so queue/status/payload on the old `Job` were always empty and the idempotency `created` flag was dropped. Use `createAndGet()` for a full `Job`.
- `OrganizationUsage` now maps `jobsToday`, `workflows`, `planDisplayName`,
  `warnings`, and per-item `percentage`/`isDisabled` from
  `GET /organizations/usage`. Those fields were previously dropped, so daily
  job quota was invisible.

- `Schedule::$tags` is now read from `GET /schedules/{id}` and backfilled from a
  `create()` call. `schedules.tags` exists on the API but the type dropped it.
- `ScheduleHistoryEntry::$completedAt` is now read from `schedule_runs.completed_at`,
  so a run's finish time is no longer discarded.
- `Worker::$metadata`, `Workflow::$metadata` and `WebhookDelivery::$payload`
  accept any JSON. They coerced anything that was not a PHP array to `null`
  (or `[]`), so an array or scalar value from the API was silently dropped;
  all three are `serde_json::Value` on the backend.
- Job list and DLQ summaries read the `job_type` and `last_error` that backend
  `0.1.112` adds to `JobSummary`.

## [1.1.0] - 2026-08-16

### Added

- Optional stable `worker_id` on worker registration. Supplying the same id
  across restarts makes registration an upsert, so a restarting worker reuses
  its row instead of leaving the old one against the plan worker cap until the
  stale-worker reaper clears it (~2 minutes). Omitting it keeps the previous
  behaviour of a server-minted UUID. An id owned by another organization
  returns 409.
- `auto_disabled` in the outgoing-webhook `last_status` domain. The backend now
  disables a webhook after 20 consecutive failed deliveries; re-enable it by
  setting `enabled: true`, which is charged against the plan webhook cap and can
  therefore return `429 QUOTA_EXCEEDED`.

### Changed

- Webhook updates can now express clearing the signing secret distinctly from
  leaving it alone. Backend 0.1.111 treats an explicit `null` as a destructive
  clear, so an untouched secret must be omitted rather than serialised.
- `failure_count` on outgoing webhooks is now counted once per delivery rather
  than once per retry attempt, so for the same failures it is roughly 5x smaller
  than before.
- Documented that `last_used` on API keys is coarse (written at most once per
  key per five minutes) and that webhook delivery history is retained by plan
  rather than kept indefinitely.

### Note

- Backend 0.1.111 no longer accepts API keys in the query string on REST
  endpoints. This SDK sends credentials as an `Authorization` header on REST;
  SSE and WebSocket connections continue to use the query string, which the
  backend still supports for those routes.

## [1.0.21] - 2026-07-19

**Breaking:** although shipped as a patch per this SDK's release precedent, this release changes the public worker API: `Worker` / `WorkerList` properties are renamed to the REST field names (`queueName`, `queueNames`, `maxConcurrency`, `currentJobs`, `registeredAt`, `updatedAt` replace `name`, `queues`, `concurrency`, `activeJobs`, `completedJobs`, `failedJobs`, `pid`, `createdAt`), `workers->heartbeat()` now returns `void` (was `Worker`), and `workers->update()` is removed (no matching backend endpoint).

### Fixed

- `Worker` / `WorkerList` now map the public REST worker fields (`queueName`, `queueNames`, `maxConcurrency`, `currentJobs`, `registeredAt`, `updatedAt`); `workers->heartbeat()` returns void (empty 200 body).
- `CreateJobParams` now omits unset retry/timeout defaults so backend queue/server policy can apply; explicitly provided values are still sent.
- gRPC worker registration now sends `workerType` and `version` instead of relying on server/proto defaults.
- The high-level worker registration payload now uses the server field names (`queueName`, `hostname`, `maxConcurrency`, configured `workerType`).
- gRPC unary calls now pass the configured timeout through generated stub call options.
- Documentation version literals now match `Spooled\Version::VERSION`.
- Worker `progress()` and `log()` now emit local job logs instead of silently no-oping.
- The realtime WebSocket example now uses a base WS URL plus JWT access token instead of appending `/api/v1/ws` and passing a raw API key.

## [1.0.20] - 2026-07-15

### Fixed

- Version surface test tracks `1.0.20` (release `1.0.19` tag failed CI before Packagist publish).

## [1.0.19] - 2026-07-15

### Fixed

- gRPC enqueue now sets `timeoutSeconds` when provided.
- Default gRPC address is `grpc.spooled.cloud:443` (was `localhost:50051`).
- `CreateJobParams` emits API `scheduledAt` / `timeoutSeconds`; `JobsResource::create` maps `scheduledFor` → `scheduledAt`.

### Added


## [1.0.18] - 2026-07-14

### Fixed

- Release workflow validates package identity before publishing.

### Changed

- Docs: refresh SDK integration guides.

## [1.0.17] - 2026-07-12

### Fixed

- `SpooledWorker` now reliably renews leases while blocking synchronous handlers
  run on PHP 8.2+, using the configured `heartbeatFraction` and the immutable
  lease ID without introducing an event-loop contract. Each renewal attempt
  creates an isolated post-fork HTTP transport with retries disabled and a
  request timeout bounded by the remaining lease plus a safety margin. Renewal
  children install dedicated signal handlers, detect orphaning, and are stopped
  with bounded TERM/KILL/reap cleanup before settlement. Terminal lease loss
  cancels the execution and is surfaced through the worker `error` event and
  logger.
- Completion and failure rejections are no longer swallowed or reported as
  successful settlements. Success counters/events advance only after the API
  confirms settlement; rejected settlements emit a contextual worker `error`.
- gRPC `renewLease()` now serializes the caller's `extensionSecs`. Normal-suite
  wire tests cover dequeue, complete, fail, and renew lease fields.
- HTTP `User-Agent` and default worker registration now read version `1.0.17`
  from the same package version source.

### Changed

- `SpooledWorker` requires `ext-pcntl` and `ext-posix` in its CLI environment for
  automatic synchronous-handler renewal. Other SDK clients remain unaffected.

## [1.0.16] - 2026-07-11

### Added

- Lease fencing (backend v0.1.94, audit F9). `ClaimedJob` and `Job` now carry
  the `lease_id` fencing token returned by claim/dequeue (exposed as
  `$leaseId`), and the worker echoes it back on complete/fail so an operation
  from a stale lease is rejected with `409 LEASE_EXPIRED` instead of clobbering
  another worker's job. Manual worker loops can opt in by passing `leaseId` in
  the params of `$client->jobs->complete()/fail()/heartbeat()`; omitting it
  keeps the legacy worker-id-only behaviour.
- gRPC client: `complete`, `fail`, and `renewLease` accept an optional
  `leaseId` param and set it on the request; `dequeue` and `getJob` surface
  the job's `leaseId`. Stubs regenerated from the shared proto
  (`Job.lease_id`, `CompleteRequest.lease_id`, `FailRequest.lease_id`,
  `RenewLeaseRequest.lease_id`).

### Fixed

- Default `User-Agent` now reports the current SDK version (it was stuck at
  `spooled-php/1.0.12`).

## [1.0.15] - 2026-07-09

### Fixed

- Realtime WebSocket typed handlers now fire. The backend emits events whose
  `type` is the PascalCase enum variant (e.g. `JobCompleted`); the client now
  maps these to the SDK's dotted event names (`job.completed`,
  `job.status_changed`, `queue.stats`, `worker.heartbeat`, etc.) before
  dispatching, so handlers registered via `on('job.completed', ...)` receive
  events. The catch-all `on('message', ...)` handler still fires for every
  message.
- Realtime WebSocket `subscribe`/`unsubscribe` now send the backend's
  `ClientCommand` shape `{cmd: 'subscribe', queue, job_id}` instead of the
  previous `{action, topic}` form. Subscriptions no longer wait on a
  subscribe acknowledgement (the server never sends one).
- HTTP `400` responses now throw `ValidationError`, matching the production
  backend which returns `400` (code `VALIDATION_ERROR`) for job/queue
  validation failures, and matching the Go SDK. `422` continues to map to
  `ValidationError`; both preserve the real HTTP status code.

## [1.0.14] - 2026-07-09

### Changed

- No functional changes over 1.0.13. Formatting-only cleanup (php-cs-fixer:
  blank line before `return`). Published as a new version because Packagist
  stable versions are immutable — a re-tag of 1.0.13 to carry this cosmetic fix
  was (correctly) blocked, so the tree is realigned and the fix ships as 1.0.14.

## [1.0.13] - 2026-07-09

### Fixed

- **Credentials are trimmed of surrounding whitespace.** API keys, access tokens,
  and refresh tokens read from a file or environment variable often carry a
  trailing newline; the client now trims them at config resolution (an
  all-whitespace value is treated as unset). Prevents a cryptic failure such as
  Go's `net/http: invalid header field value` on a newline-tainted key.

## [1.0.12] - 2026-07-08

### Changed

- **`realtime()` now caches the exchanged JWT instead of logging in on every
  call/reconnect**: when only an API key is configured, `SpooledClient::realtime()`
  exchanges it for a JWT via `POST /api/v1/auth/login`. Previously this exchange
  ran again on each realtime setup, so reconnect storms could hammer the login
  endpoint and hit its `429` rate limit. The JWT is now cached on the client
  instance and reused across `realtime()` calls and reconnects until it nears
  expiry. Expiry is read from the JWT `exp` claim by base64-decoding the payload
  (no signature verification) and treating the token as expired ~60s early;
  a fresh login happens only when no token is cached or the cached one is at/near
  expiry. An explicitly configured access token continues to be used verbatim.
- A `null` refresh token returned by the login endpoint is now handled safely
  during the exchange (it is no longer forwarded to `setRefreshToken()`).

## [1.0.11] - 2026-07-08

### Fixed

- **`schedules->list()` always returned an empty list**: the API
  `GET /api/v1/schedules` responds with a bare top-level JSON array
  (`[{...}, {...}]`), but `ScheduleList::fromArray()` only read the wrapped keys
  (`schedules`/`data`), which are absent for a bare array. Existing schedules
  were therefore silently invisible to SDK users, with no error raised. Confirmed
  by a live production test. `ScheduleList::fromArray()` now detects a bare array
  and parses it, mirroring the handling already present in `JobList` and
  `WorkflowList`, while still supporting the wrapped `{"schedules": [...]}` shape.
- **Same silent-empty-list bug in sibling list types**: the backend list
  endpoints for API keys, queues, workers, outgoing webhooks, webhook deliveries
  and organizations all return bare top-level arrays as well. `ApiKeyList`,
  `QueueList`, `WorkerList`, `WebhookList`, `WebhookDeliveryList` and
  `OrganizationList` `fromArray()` methods now handle the bare-array shape too.
  (`JobList` and `WorkflowList` already handled it and were left unchanged.)

## [1.0.10] - 2026-07-08

### Fixed

- **Schedules could not be created**: `SchedulesResource::create()` (and
  `update()`) sent the SDK's documented parameter aliases through unmapped, so
  every schedules example in the README failed with HTTP 422. The aliases
  `queue`, `schedule`/`cron` and `payload` are now mapped to the API's
  `queue_name`, `cron_expression` and `payload_template` fields, mirroring how
  `JobsResource::create()` maps `queue`. The canonical field names
  (`queueName`/`cronExpression`/`payloadTemplate`) still pass through unchanged.
- **`schedules->create()` returned a Schedule with `timezone = null`**: the
  create endpoint returns only `{id, name, cron_expression, next_run_at}` and
  never echoes `timezone` (nor `queue_name`/`payload_template`). Those fields are
  now backfilled from the request so the returned Schedule matches a follow-up
  `schedules->get()`; `timezone` falls back to the backend default `UTC` when the
  caller omits it.

## [1.0.9] - 2026-07-08

### Fixed

- **Opaque job payloads were corrupted**: the client recursively snake_cased/
  camelCased the entire request/response, mangling user `payload`/`result`/
  `metadata` keys and breaking cross-SDK interop. Those subtrees are now sent
  byte-for-byte.
- **Circuit breaker** tripped on every 4xx (it checked a non-existent method); it now
  only counts 429/5xx/network errors.
- **SSE** authenticates with `Authorization: Bearer` (the backend ignores `X-API-Key`).
- **WebSocket** connects only with a JWT `?token=` and fails loudly if no access token
  is available (the ignored `?api_key=` fallback was removed).
- **Reconnect** no longer re-enters the React event loop (`Loop::run()`).

## [1.0.8] - 2026-07-07

### Security

- Raised dependency security floors for `protobuf` and `guzzlehttp/guzzle`
  (and dev tooling).

### Documentation

- Use the real `sp_live_` / `sp_test_` key prefix in the README examples.

## [1.0.7] - 2025-12-21

### Changed

- Added Live Demo (SpriteForge) link to README

## [1.0.6] - 2025-12-20

### Fixed

- Corrected docs URL to spooled.cloud/docs

## [1.0.5] - 2025-12-19

### Changed

- Added tag filtering example for job listing in README

## [1.0.4] - 2025-12-19

### Fixed

- Removed trailing newlines across source files, docs, and CI config

## [1.0.3] - 2025-12-18

### Fixed

- Use fake test keys (`sp_test_*`) in gRPC tests to avoid GitHub push protection

## [1.0.2] - 2025-01-18

### Fixed
- Fixed PHP CS Fixer code style issues (import statements, string quotes)
- Added missing `@group grpc` and `@group realtime` test annotations for CI
- Added unit tests for gRPC options and SSE event parsing
- Fixed CI exit code issue by adding `--no-coverage` to composer test scripts

### Added
- `tests/Unit/Grpc/GrpcClientTest.php` - gRPC options unit tests
- `tests/Unit/Realtime/SseClientTest.php` - SSE event parsing unit tests
- `examples/error-handling.php` - Comprehensive error handling example

### Documentation
- Added `docs/configuration.md` - All configuration options guide
- Added `docs/grpc.md` - High-performance gRPC transport guide
- Added `docs/workers.md` - SpooledWorker runtime guide
- Added `docs/workflows.md` - DAG workflows guide
- Added `docs/resources.md` - Complete API reference

## [1.0.0] - 2025-01-18

### Added
- Initial SDK implementation with full REST API support
- Jobs resource: create, get, list, cancel, retry, boost priority, batch operations
- Queues resource: list, get, update config, stats, pause/resume, delete
- Workers resource: list, register, heartbeat, deregister
- Schedules resource: CRUD, pause/resume, trigger, history
- Workflows resource: CRUD, cancel, retry, job dependencies
- Webhooks resource: CRUD, test, deliveries, retry delivery
- API Keys resource: CRUD
- Organizations resource: CRUD, usage, members, webhook tokens
- Admin resource: all administrative operations
- Auth resource: login, refresh, logout, email verification flows
- Dashboard, Health, and Metrics resources
- Webhook ingestion with GitHub and Stripe signature validation
- Worker runtime with polling, concurrency, heartbeats, and graceful shutdown
- Realtime support (SSE and WebSocket clients)
- Optional gRPC transport support
- Retry policy with exponential backoff and jitter
- Circuit breaker pattern implementation
- Comprehensive error handling with typed exceptions
- Full test coverage for core functionality
- Script parity with Node.js and Python SDKs

### Client Surface (Node.js/Python Parity)
- `SpooledClient::grpc()` - Lazy-initialized gRPC client access
- `SpooledClient::realtime()` - Unified realtime client (SSE/WebSocket)
- `SpooledClient::getCircuitBreakerStats()` - Circuit breaker metrics
- `SpooledClient::close()` - Clean up all connections

### Authentication
- Bearer token authentication for API keys (matches Node.js/Python SDKs)
- JWT token support with automatic refresh
- Admin key support for administrative operations

### Webhook Ingestion (Node.js Parity)
- `POST /webhooks/{orgId}/github` - GitHub webhook ingestion
- `POST /webhooks/{orgId}/stripe` - Stripe webhook ingestion
- `POST /webhooks/{orgId}/custom` - Custom webhook ingestion
- Signature validation helpers for GitHub and Stripe

### Examples
- `basic-usage.php` - Getting started with the SDK
- `worker-example.php` - Job processing with SpooledWorker
- `workflow-example.php` - DAG workflows with dependencies
- `scheduled-jobs.php` - Cron schedules
- `grpc-example.php` - High-performance gRPC transport
- `realtime-example.php` - SSE/WebSocket event streaming
- `webhook-ingestion-example.php` - Webhook validation and ingestion
