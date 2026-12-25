<?php

declare(strict_types=1);

namespace Spooled\Worker;

use DateTimeImmutable;
use JsonException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Spooled\Config\CircuitBreakerConfig;
use Spooled\Config\ClientOptions;
use Spooled\Config\RetryConfig;
use Spooled\Errors\ConflictError;
use Spooled\Errors\NotFoundError;
use Spooled\Errors\RateLimitError;
use Spooled\Errors\ServerError;
use Spooled\Errors\SpooledError;
use Spooled\Errors\TimeoutError;
use Spooled\Resources\JobsResource;
use Spooled\Resources\WorkersResource;
use Spooled\SpooledClient;
use Spooled\Types\ClaimedJob;
use Spooled\Types\JobStatus;
use Spooled\Util\FailureText;
use Spooled\Util\JsonText;
use Spooled\Version;
use Throwable;

/**
 * Spooled Worker - processes jobs from a queue.
 *
 * Matches the Node.js SDK SpooledWorker API pattern.
 *
 * Handlers run one at a time in this process. A forked child renews the running
 * job's lease and sends the worker heartbeat while the handler blocks.
 * `stop()` (from a signal handler or anywhere else) only requests a stop: the
 * running job finishes and is acknowledged, then the worker deregisters and
 * `start()` returns. See "Graceful Shutdown" in docs/workers.md.
 *
 * @example
 * ```php
 * $worker = new SpooledWorker($client, [
 *     'queueName' => 'my-queue',
 *     'concurrency' => 10,
 * ]);
 *
 * $worker->process(function (JobContext $ctx) {
 *     // Process job
 *     return ['success' => true];
 * });
 *
 * $worker->on('job:completed', function ($data) {
 *     echo "Job completed: {$data['jobId']}\n";
 * });
 *
 * $worker->start();
 *
 * // Later: graceful shutdown
 * $worker->stop();
 * ```
 */
class SpooledWorker
{
    private const RENEWAL_SAFETY_FRACTION = 0.1;

    private const MIN_RENEWAL_SAFETY_SECONDS = 0.05;

    private const MAX_RENEWAL_SAFETY_SECONDS = 1.0;

    /** A lease is renewed after this share of it at the latest, whatever `heartbeatFraction` says. */
    private const MAX_RENEWAL_FRACTION = 0.9;

    private const CHILD_STOP_GRACE_SECONDS = 0.25;

    private const CHILD_WAIT_POLL_MICROS = 10_000;

    /**
     * Jobs claimed per poll. Handlers run serially in this process, so claiming
     * more than one only parks the extra jobs' leases until their turn; once the
     * earlier handlers outlast the lease, the later jobs start already expired.
     */
    private const MAX_CLAIM_PER_POLL = 1;

    /** How long giving back one job at a stop may take at most. */
    private const RELEASE_TIMEOUT_SECONDS = 5.0;

    /** Slice used while idle so a stop request or signal is noticed promptly. */
    private const IDLE_SLICE_MICROS = 100_000;

    /** Retry a failed worker heartbeat after this long (seconds), at most. */
    private const WORKER_HEARTBEAT_RETRY_SECONDS = 5.0;

    /**
     * The lease renewal child stops extending a lease this long (seconds) after
     * the job's own timeout, in case the handler is stuck inside a native call
     * that the timeout signal cannot interrupt.
     */
    private const RENEWAL_TIMEOUT_GRACE_SECONDS = 2.0;

    /** First pause (seconds) between two rounds of sending an acknowledgement the API did not answer; it doubles. */
    private const SETTLE_RETRY_SECONDS = 1.0;

    private const SETTLE_MAX_RETRY_SECONDS = 30.0;

    /** The last acknowledgement is sent this long (seconds) before the lease ends. */
    private const SETTLE_LEASE_MARGIN_SECONDS = 0.5;

    /** An acknowledgement that the API fails for this long while it accepts other calls is given up. */
    private const SETTLE_GIVE_UP_SECONDS = 60.0;

    /** Longest time limit of a worker heartbeat sent while an acknowledgement waits. */
    private const MAX_HEARTBEAT_BUDGET_SECONDS = 5.0;

    /** Length of a packed double. */
    private const LEASE_END_BYTES = 8;

    private const MIN_POLL_INTERVAL_MILLIS = 100;

    /** Longest `Retry-After` waited for between two claims: the worker heartbeat must not stop. */
    private const MAX_CLAIM_WAIT_SECONDS = 30.0;

    private const MIN_WORKER_HEARTBEAT_INTERVAL_SECONDS = 0.1;

    /** A worker heartbeat in the child may not block longer than this share of the safe lease time. */
    private const MIN_WORKER_HEARTBEAT_BUDGET_SECONDS = 0.05;

    private readonly SpooledClient $client;

    private readonly WorkerConfig $config;

    private readonly LoggerInterface $logger;

    private WorkerState $state = WorkerState::IDLE;

    private ?string $workerId = null;

    /** @var callable|null */
    private $handler = null;

    /** @var array<string, ActiveJob> */
    private array $activeJobs = [];

    private int $completedJobs = 0;

    private int $failedJobs = 0;

    private ?float $lastWorkerHeartbeat = null;

    /** stop() arrived while start() was still registering. */
    private bool $stopRequested = false;

    /** When stop() was called (microtime); starts the shutdown-timeout clock. */
    private ?float $stopRequestedAt = null;

    /** True only while the user handler is on the stack; gates the timeout alarm. */
    private bool $handlerRunning = false;

    /** When (microtime) the running handler is aborted for its job timeout next. */
    private ?float $nextTimeoutAbort = null;

    /** When (microtime) the running handler was last aborted for the shutdown timeout. */
    private ?float $lastShutdownAbort = null;

    /** The first abort raised in the running handler; still set when the handler caught it. */
    private JobTimeoutError|ShutdownTimeoutError|null $abort = null;

    /** @var callable|int|null */
    private mixed $previousAlarmHandler = null;

    private ?int $leaseRenewalPid = null;

    /**
     * How the renewal child tells the parent until when the lease now runs: it
     * writes to the second stream, the parent reads from the first.
     *
     * @var array{resource, resource}|null
     */
    private ?array $leaseEndStreams = null;

    /** The job whose lease the renewal child extends. */
    private ?ActiveJob $leaseRenewalJob = null;

    /** In the renewal child: an earlier message is still in the stream. */
    private bool $leaseEndReported = false;

    /** @var array<int, true> */
    private array $unreapedRenewalPids = [];

    /** @var callable|int|null */
    private mixed $previousLeaseLossHandler = null;

    private ?bool $previousAsyncSignals = null;

    private bool $renewalChildCleanExit = false;

    /** @var array<string, array<callable>> */
    private array $eventHandlers = [];

    public function __construct(
        SpooledClient $client,
        WorkerConfig|array $options,
        ?LoggerInterface $logger = null,
    ) {
        $this->client = $client;
        $this->config = $options instanceof WorkerConfig
            ? $options
            : WorkerConfig::fromArray($options);
        $clientLogger = $client->getLogger();
        $this->logger = $logger ?? $clientLogger ?? new NullLogger();
    }

    /**
     * Get current worker state.
     */
    public function getState(): string
    {
        return $this->state->value;
    }

    /**
     * Check if worker is shutting down.
     */
    public function isShuttingDown(): bool
    {
        return $this->state === WorkerState::STOPPING || $this->state === WorkerState::STOPPED;
    }

    /**
     * Get worker ID (available after start).
     */
    public function getWorkerId(): ?string
    {
        return $this->workerId;
    }

    /**
     * Get number of active jobs.
     */
    public function getActiveJobCount(): int
    {
        return count($this->activeJobs);
    }

    /**
     * Get completed jobs count.
     */
    public function getCompletedJobs(): int
    {
        return $this->completedJobs;
    }

    /**
     * Get failed jobs count.
     */
    public function getFailedJobs(): int
    {
        return $this->failedJobs;
    }

    /**
     * Register job handler.
     *
     * Must be called before start().
     *
     * The return value is stored as the job's result. An array or object is
     * that JSON value. A string, number, or bool is stored as itself, not
     * wrapped in {"result": ...}. For null (or no return) the value given to
     * `JobContext::setResult()` is stored, else SQL NULL. A value json_encode
     * cannot represent fails the job.
     *
     * @param callable(JobContext): mixed $handler
     */
    public function process(callable $handler): void
    {
        if ($this->state !== WorkerState::IDLE) {
            throw new RuntimeException('Cannot set handler after worker has started');
        }
        $this->handler = $handler;
    }

    /**
     * Add event listener.
     *
     * @param callable(array<string, mixed>): void $handler
     * @return callable Unsubscribe function
     */
    public function on(string $event, callable $handler): callable
    {
        if (!isset($this->eventHandlers[$event])) {
            $this->eventHandlers[$event] = [];
        }
        $this->eventHandlers[$event][] = $handler;

        // Return unsubscribe function
        return fn () => $this->off($event, $handler);
    }

    /**
     * Remove event listener.
     */
    public function off(string $event, callable $handler): void
    {
        if (isset($this->eventHandlers[$event])) {
            $this->eventHandlers[$event] = array_filter(
                $this->eventHandlers[$event],
                fn ($h) => $h !== $handler,
            );
        }
    }

    /**
     * Start the worker.
     *
     * This method blocks until stop() is called, then returns once the running
     * job (if any) has been acknowledged and the worker has deregistered.
     */
    public function start(): void
    {
        if ($this->state !== WorkerState::IDLE) {
            throw new RuntimeException("Cannot start worker in state: {$this->state->value}");
        }

        if ($this->handler === null) {
            throw new RuntimeException('No job handler registered. Call process() first.');
        }

        $this->assertLeaseRenewalSupport();
        $this->state = WorkerState::STARTING;
        $this->debug("Starting worker for queue: {$this->config->queueName}");

        try {
            // Register with the API
            $registrationParams = [
                'queueName' => $this->config->queueName,
                'hostname' => $this->config->hostname ?? gethostname() ?: 'php-worker',
                'maxConcurrency' => $this->config->concurrency,
                'workerType' => $this->config->workerType,
                'version' => $this->config->version ?? Version::VERSION,
                'metadata' => $this->config->metadata ?? [],
            ];

            // A configured worker ID makes registration an upsert, so a restart
            // reuses this worker's row instead of leaving the old one occupying
            // a plan worker-cap slot until it has been silent for 90 seconds.
            if ($this->config->workerId !== null && $this->config->workerId !== '') {
                $registrationParams['workerId'] = $this->config->workerId;
            }

            $registration = $this->client->workers->register($registrationParams);

            $this->workerId = $registration->id;
            $this->debug("Worker registered: {$this->workerId}");

            $this->state = WorkerState::RUNNING;
            $this->emit(WorkerEvent::STARTED->value, [
                'workerId' => $this->workerId,
                'queueName' => $this->config->queueName,
            ]);

            // A stop() that arrived mid-registration is honoured now.
            if ($this->stopRequested) {
                $this->stop();
            }

            // Main poll loop
            $this->runPollLoop();

        } catch (Throwable $e) {
            $this->state = WorkerState::ERROR;
            $this->emit(WorkerEvent::ERROR->value, ['error' => $e]);

            throw $e;
        } finally {
            $this->cleanup();
        }
    }

    /**
     * Ask the worker to stop gracefully.
     *
     * This only requests the stop and returns at once, so it is safe to call
     * from a signal handler, which PHP runs on top of the handler that is
     * currently executing. The worker stops claiming jobs; a job already running
     * finishes and its result is sent (`complete`, or `fail` if the handler
     * threw); then the worker deregisters last and `start()` returns.
     *
     * If the running handler is still going `shutdownTimeout` milliseconds
     * after this call, it is aborted and the job is failed with
     * "Worker shutdown timeout". Handlers can poll `JobContext::isCancelled()`
     * to wrap up early.
     */
    public function stop(): void
    {
        if ($this->state === WorkerState::STARTING) {
            // Registration is still in flight; start() picks this up right after it.
            $this->stopRequested = true;

            return;
        }

        if ($this->state !== WorkerState::RUNNING) {
            return;
        }

        $this->state = WorkerState::STOPPING;
        $this->stopRequestedAt = $this->settleClock();
        $this->debug('Stop requested; the running job, if any, may finish');

        // Start the shutdown clock for a handler that is already running.
        if ($this->handlerRunning) {
            $this->rearmHandlerAlarm();
        }
    }

    /**
     * Main poll loop.
     */
    private function runPollLoop(): void
    {
        while ($this->state === WorkerState::RUNNING) {
            $this->dispatchSignals();
            if ($this->state !== WorkerState::RUNNING) {
                break;
            }

            // Send worker heartbeat if needed
            $this->maybeWorkerHeartbeat();

            // Check capacity
            $availableSlots = $this->config->concurrency - count($this->activeJobs);
            if ($availableSlots <= 0) {
                $this->pause();
                continue;
            }

            // Try to claim jobs
            try {
                $result = $this->client->jobs->claim([
                    'queueName' => $this->config->queueName,
                    'workerId' => $this->workerId,
                    'limit' => min($availableSlots, self::MAX_CLAIM_PER_POLL),
                    'leaseDurationSecs' => $this->config->leaseDuration,
                ]);

                $this->processClaimedJobs($result->jobs);

                if (count($result->jobs) === 0) {
                    $this->pause();
                }
            } catch (Throwable $e) {
                $this->debug("Poll failed: {$e->getMessage()}");
                $this->emit(WorkerEvent::ERROR->value, ['error' => $e]);
                $this->pause(self::retryAfter($e));
            }
        }
    }

    /**
     * Run the jobs of one claim, one after another.
     *
     * The claim asks for a single job, so this normally gets one. If the server
     * returns more, the ones waiting keep their leases renewed by the renewal
     * child (see runLeaseRenewalLoop) until their turn.
     *
     * @param array<ClaimedJob> $jobs
     */
    private function processClaimedJobs(array $jobs): void
    {
        foreach ($jobs as $index => $job) {
            // A signal that arrived with the claim answer may still be waiting.
            $this->dispatchSignals();

            // After a stop no new work starts: a job whose handler has not begun
            // is given back. Without a lease id that is not possible; then the
            // first job runs and any other is left to its lease.
            if ($this->state !== WorkerState::RUNNING) {
                if ($job->leaseId !== null) {
                    $this->releaseJob($job);

                    continue;
                }
                if ($index > 0) {
                    $this->logger->warning("[SpooledWorker] Stop requested; not starting job {$job->id}, its lease will expire");

                    continue;
                }
            }

            $this->processJob($job, array_slice($jobs, $index + 1));
        }
    }

    /**
     * Give back a claimed job that will not be run. Best effort, one attempt,
     * within what is left of the shutdown timeout: a server that cannot release
     * (older than 0.1.134), or that no longer counts the job as this worker's,
     * leaves it to the end of the lease.
     */
    private function releaseJob(ClaimedJob $job): void
    {
        if (!$this->workerId) {
            return;
        }

        $deadline = $this->shutdownDeadline();
        $seconds = $deadline === null
            ? self::RELEASE_TIMEOUT_SECONDS
            : min(self::RELEASE_TIMEOUT_SECONDS, $deadline - $this->settleClock());
        // Under a millisecond would be no timeout at all.
        if ($seconds < 0.001) {
            return;
        }

        try {
            $this->client->jobs->release($job->id, ['workerId' => $this->workerId, 'leaseId' => $job->leaseId], $seconds);
            $this->debug("Job released without being run: {$job->id}");
        } catch (Throwable $e) {
            $this->debug("Job {$job->id} was not released: {$e->getMessage()}");
        }
    }

    /**
     * Process a single job.
     *
     * @param array<ClaimedJob> $pendingJobs Jobs claimed in the same batch that still wait for their turn
     */
    private function processJob(ClaimedJob $job, array $pendingJobs = []): void
    {
        $leaseEndsAt = $this->settleClock() + $this->config->leaseDuration;
        $this->emit(WorkerEvent::JOB_CLAIMED->value, [
            'jobId' => $job->id,
            'queueName' => $job->queueName,
        ]);

        $activeJob = new ActiveJob($job, new DateTimeImmutable(), leaseEndsAt: $leaseEndsAt);
        $this->activeJobs[$job->id] = $activeJob;

        $this->emit(WorkerEvent::JOB_STARTED->value, [
            'jobId' => $job->id,
            'queueName' => $job->queueName,
        ]);

        $context = new JobContext(
            jobId: $job->id,
            queueName: $job->queueName,
            payload: $job->payload,
            retryCount: $job->retryCount,
            maxRetries: $job->maxRetries,
            worker: $this,
        );

        $handlerStarted = false;
        $returned = false;
        $result = null;
        $abort = null;

        try {
            $this->startLeaseRenewal($activeJob, $pendingJobs);
            $handlerStarted = true;

            try {
                $this->beginHandlerGuard($job);
                $result = ($this->handler)($context);
                $returned = true;
            } finally {
                $abort = $this->endHandlerGuard();
                // Renewal must be fully cancelled and reaped before settlement so
                // it can never race complete/fail or renew a replacement lease.
                $this->stopLeaseRenewal();
            }

            if ($activeJob->cancelled) {
                $this->debug("Job {$job->id} was cancelled");

                return;
            }

            if ($abort !== null) {
                // The handler caught the abort and went on past its deadline.
                $this->settleAbortedJob($job, $abort, false, null);

                return;
            }

            // Completes even when stop() was requested meanwhile: a handler that
            // finished must never have its result dropped.
            $result ??= $context->getResult();
            $this->completeJob($job, $result);
        } catch (LeaseLostException $e) {
            $activeJob->cancelled = true;
            $this->reportWorkerError($e, $job, 'renew');
        } catch (JobTimeoutError|ShutdownTimeoutError $e) {
            // Again: the alarm may have landed after the handler had returned,
            // in the middle of the clean-up above.
            $this->endHandlerGuard();
            $this->stopLeaseRenewal();
            $this->settleAbortedJob($job, $e, $returned, $result);
        } catch (Throwable $e) {
            if (!$handlerStarted) {
                $this->reportWorkerError($e, $job, 'renew');

                return;
            }

            if ($activeJob->cancelled) {
                $this->debug("Job {$job->id} was cancelled");

                return;
            }

            $this->failJob($job, $e->getMessage());
        } finally {
            $this->stopLeaseRenewal();
            unset($this->activeJobs[$job->id]);
        }
    }

    /**
     * Settle a job whose handler was aborted by the job timeout or by the
     * shutdown timeout.
     *
     * If the handler had in fact already returned when the alarm landed (the
     * window is a few instructions), its result is sent, not discarded.
     */
    private function settleAbortedJob(ClaimedJob $job, Throwable $abort, bool $returned, mixed $result): void
    {
        if ($returned) {
            $this->completeJob($job, $result);

            return;
        }

        if ($abort instanceof JobTimeoutError) {
            $this->emit(WorkerEvent::JOB_TIMEOUT->value, [
                'jobId' => $job->id,
                'queueName' => $job->queueName,
                'timeoutSeconds' => $job->timeoutSeconds,
            ]);
            $this->failJob($job, 'Job timeout exceeded');

            return;
        }

        $this->failJob($job, 'Worker shutdown timeout');
    }

    /**
     * Complete a job.
     *
     * The handler return value is sent as the job result. Arrays and objects
     * stay themselves. A string, number, or bool is sent as that JSON value,
     * not wrapped in {"result": ...} (that wrapper made a returned "done"
     * read back as an object). Null stays SQL NULL.
     */
    private function completeJob(ClaimedJob $job, mixed $result): void
    {
        if (!$this->workerId) {
            return;
        }

        try {
            $resultValue = $this->handlerResultValue($result);
        } catch (JsonException $e) {
            // Sending the value would fail in the HTTP encoder and leave the
            // job processing until its lease expired, with the real reason lost.
            $this->failJob($job, 'Job result cannot be JSON-encoded: ' . $e->getMessage());

            return;
        }

        try {
            $params = [
                'workerId' => $this->workerId,
                'result' => $resultValue,
            ];

            // Echo the lease fencing token from claim so completion applies
            // only to the lease this worker actually holds.
            if ($job->leaseId !== null) {
                $params['leaseId'] = $job->leaseId;
            }

            $this->settle($job, fn (bool $once): array => $this->client->jobs->complete($job->id, $params, $once), $params);

            $this->completedJobs++;
            $this->emit(WorkerEvent::JOB_COMPLETED->value, [
                'jobId' => $job->id,
                'queueName' => $job->queueName,
                'result' => $resultValue,
            ]);

            $this->debug("Job completed: {$job->id}");

        } catch (Throwable $e) {
            $this->reportWorkerError($e, $job, 'complete');

            if (self::isResultRefused($e)) {
                // Without a fail the job would stay processing until its lease ends,
                // and then run again to the same end.
                $this->failJob($job, "The server did not accept the job result: {$e->getMessage()}");
            }
        }
    }

    /**
     * Whether a complete failed because of the result itself: the API finds it
     * invalid or cannot store it, or it is too large. A 413 counts whoever sent it,
     * because the limit of a proxy is just as final.
     */
    private static function isResultRefused(Throwable $error): bool
    {
        return $error instanceof SpooledError
            && ($error->statusCode === 413
                || (!$error->isForeignAnswer() && in_array($error->statusCode, [400, 422, 500], true)));
    }

    /**
     * Send an acknowledgement until the API has answered it.
     *
     * An API that restarts just when a job ends must not cost the result: one
     * call with its retries gives up after a few seconds, long before the lease
     * ends. Until then the API decides, because every attempt carries the lease
     * id. The lease ends one lease length after the claim or the last renewal,
     * not after the end of the handler. Once stop() was called, the shutdown
     * timeout bounds this too.
     *
     * The pauses grow, and the worker goes on sending its own heartbeat. When the
     * API accepts that and itself still answers this one call with a 5xx after a
     * minute, the job is the problem: it is given up, so that the others do not
     * wait for its lease.
     *
     * The attempts are made here and not by the client's retries, whose pauses do
     * not know when the lease ends. Only when there is no time left from the
     * start, as after the shutdown timeout, does the client retry a few times.
     *
     * @param callable(bool): array<string, mixed> $send Its argument: whether to send only once
     * @param array<string, mixed> $params What is sent: a `result` or an `error`
     */
    private function settle(ClaimedJob $job, callable $send, array $params): void
    {
        $startedAt = $this->settleClock();
        $leaseEndsAt = ($this->activeJobs[$job->id] ?? null)->leaseEndsAt ?? $startedAt + $this->config->leaseDuration;
        // The last attempt starts a moment before the lease ends, also when the
        // server asked for a longer wait: after that nothing can be saved.
        $left = fn (): float => min(
            $leaseEndsAt - self::SETTLE_LEASE_MARGIN_SECONDS,
            ($this->shutdownDeadline() ?? INF) - self::SETTLE_RETRY_SECONDS,
        ) - $this->settleClock();
        $once = $left() > 0;
        $pause = self::SETTLE_RETRY_SECONDS;
        $apiWorks = false;

        while (true) {
            try {
                $confirmed = $send($once)['success'] ?? null;
                if ($confirmed === true) {
                    return;
                }
                if ($confirmed !== null) {
                    throw new RuntimeException("The API rejected the acknowledgement of job {$job->id}");
                }
                $error = SpooledError::invalidResponse(200, 'it does not confirm the acknowledgement');
            } catch (SpooledError $e) {
                // The API was there when the job was claimed: a redirect is an outage, too.
                if (!$e->isTemporary(true)) {
                    $stored = $this->isStored($job, $e, $params);
                    if ($stored === true) {
                        return;
                    }
                    if ($stored === false) {
                        throw $e;
                    }
                }
                $error = $e;
            }

            if ($apiWorks
                && $error instanceof ServerError
                && !$error->isForeignAnswer()
                && $this->settleClock() - $startedAt >= self::SETTLE_GIVE_UP_SECONDS) {
                throw $error;
            }

            $once = true;
            $wait = $left();
            if ($wait <= 0) {
                throw $error;
            }
            if ($this->stopRequestedAt !== null) {
                $pause = self::SETTLE_RETRY_SECONDS;
            }

            $this->logger->warning("[SpooledWorker] Job {$job->id} is not acknowledged yet, trying again: {$error->getMessage()}");
            $apiWorks = $this->waitOnline(min($wait, max($pause, self::retryAfter($error) ?? 0.0)));
            $pause = min($pause * 2, self::SETTLE_MAX_RETRY_SECONDS);
        }
    }

    /**
     * Wait between two acknowledgements and keep the worker online meanwhile: the
     * scheduler marks one offline after two minutes without a heartbeat. A stop
     * request ends the wait.
     *
     * @return bool Whether the API accepted a worker heartbeat
     */
    private function waitOnline(float $seconds): bool
    {
        $until = $this->settleClock() + $seconds;
        $stopping = $this->stopRequestedAt !== null;
        $accepted = false;

        while (($remaining = $until - $this->settleClock()) > 0) {
            // It has to end before the next attempt, which matters more.
            $accepted = $this->maybeWorkerHeartbeat($remaining) || $accepted;
            $this->settleWait(max(0.0, min(self::IDLE_SLICE_MICROS / 1_000_000, $until - $this->settleClock())));
            $this->dispatchSignals();

            // @phpstan-ignore-next-line stop() may have been called from a signal handler
            if (!$stopping && $this->stopRequestedAt !== null) {
                break;
            }
        }

        return $accepted;
    }

    /**
     * Whether a refused acknowledgement is stored all the same: an earlier attempt
     * was carried out and only its answer was lost. Null when the API cannot say
     * it just now.
     *
     * The job itself is the proof, not the refusal. A 409 also means that the lease
     * is gone, and the attempts seen here do not tell either: cURL repeats a
     * request on its own when a kept-alive connection breaks.
     *
     * @param array<string, mixed> $params
     */
    private function isStored(ClaimedJob $job, SpooledError $refusal, array $params): ?bool
    {
        if (!$refusal instanceof ConflictError && !$refusal instanceof NotFoundError) {
            return false;
        }

        try {
            $stored = $this->client->jobs->get($job->id);
        } catch (SpooledError $e) {
            return $e->isTemporary(true) ? null : false;
        }

        if (!isset($params['error'])) {
            if ($stored->status !== JobStatus::COMPLETED->value) {
                return false;
            }

            // It keeps the lease it was completed with. The result is no proof of its
            // own: another worker may have returned the same one.
            return $stored->leaseId !== null && $job->leaseId !== null
                ? $stored->leaseId === $job->leaseId
                : JsonText::same($stored->result, JsonText::withoutNul($params['result'] ?? null));
        }

        // When the lease ran out instead, the API has put an error of its own there;
        // when another worker has failed the job since, the count went up twice.
        return FailureText::isStoredAs((string) $params['error'], $stored->error)
            && $stored->retryCount === min($job->retryCount + 1, $job->maxRetries);
    }

    private static function retryAfter(Throwable $error): ?float
    {
        return $error instanceof RateLimitError || $error instanceof ServerError ? $error->retryAfter : null;
    }

    /**
     * JSON value to store for a handler return.
     *
     * Arrays and objects pass through unchanged. Scalars pass through too, so
     * the stored result is the value the handler returned. Null stays null.
     *
     * @throws JsonException when the value cannot be represented as JSON
     */
    private function handlerResultValue(mixed $result): mixed
    {
        if ($result === null) {
            return null;
        }

        $encoded = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($encoded)) {
            throw new JsonException('Job result cannot be JSON-encoded');
        }

        return $result;
    }

    /**
     * Fail a job.
     */
    private function failJob(ClaimedJob $job, string $error): void
    {
        if (!$this->workerId) {
            return;
        }

        // The API rejects an empty or over-long message (400), which would leave
        // the job processing until its lease expired and lose the real error.
        $error = FailureText::coerce($error);
        $willRetry = $job->retryCount < $job->maxRetries;

        try {
            $params = [
                'workerId' => $this->workerId,
                'error' => $error,
            ];

            // Echo the lease fencing token from claim so the failure applies
            // only to the lease this worker actually holds.
            if ($job->leaseId !== null) {
                $params['leaseId'] = $job->leaseId;
            }

            $this->settle($job, fn (bool $once): array => $this->client->jobs->fail($job->id, $params, $once), $params);

            $this->failedJobs++;
            $this->emit(WorkerEvent::JOB_FAILED->value, [
                'jobId' => $job->id,
                'queueName' => $job->queueName,
                'error' => $error,
                'willRetry' => $willRetry,
            ]);

            $this->debug("Job failed: {$job->id} - {$error}");

        } catch (Throwable $e) {
            $this->reportWorkerError($e, $job, 'fail');
        }
    }

    /**
     * @param array<ClaimedJob> $pendingJobs Claimed jobs waiting behind this one; the child keeps their leases alive too
     */
    private function startLeaseRenewal(ActiveJob $activeJob, array $pendingJobs = []): void
    {
        if (!$this->workerId) {
            return;
        }

        $this->reapRenewalChildren();
        $this->assertLeaseRenewalSupport();

        $parentPid = getmypid();
        if ($parentPid === false) {
            throw new RuntimeException('Unable to determine worker process ID for lease renewal.');
        }

        $this->previousLeaseLossHandler = pcntl_signal_get_handler(SIGUSR1);
        $this->previousAsyncSignals = pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, function () use ($activeJob): void {
            $activeJob->cancelled = true;

            throw new LeaseLostException("Lease lost while processing job {$activeJob->job->id}");
        });

        $renewalOptions = $this->client->getOptions();
        $controlSignals = [SIGTERM, SIGINT, SIGHUP, SIGQUIT, SIGUSR1];
        $previousSignalMask = [];
        if (!pcntl_sigprocmask(SIG_BLOCK, $controlSignals, $previousSignalMask)) {
            $this->restoreLeaseLossHandler();

            throw new RuntimeException('Unable to block signals while starting lease renewal process.');
        }

        $this->leaseEndStreams = $this->openLeaseEndStreams();
        $pid = pcntl_fork();
        if ($pid === -1) {
            pcntl_sigprocmask(SIG_SETMASK, $previousSignalMask);
            $this->leaseEndStreams = null;
            $this->restoreLeaseLossHandler();

            throw new RuntimeException('Unable to start lease renewal process.');
        }

        if ($pid === 0) {
            $this->configureRenewalChild($parentPid, $previousSignalMask);

            try {
                $this->runLeaseRenewalLoop($activeJob->job, $pendingJobs, $parentPid, $renewalOptions);
            } catch (Throwable) {
                // The loop never returns. If it somehow throws, the child must
                // not unwind into the parent's code path (it would run the job
                // a second time); tell the parent the lease can no longer be kept.
            }
            $this->signalLeaseLoss($parentPid);
        }

        pcntl_sigprocmask(SIG_SETMASK, $previousSignalMask);
        $this->leaseRenewalPid = $pid;
        $this->leaseRenewalJob = $activeJob;
    }

    /**
     * Null when the system gives none: the lease then counts from the claim.
     *
     * @return array{resource, resource}|null
     */
    private function openLeaseEndStreams(): ?array
    {
        $streams = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($streams === false) {
            return null;
        }
        foreach ($streams as $stream) {
            stream_set_blocking($stream, false);
            stream_set_read_buffer($stream, 0);
        }

        return [$streams[0], $streams[1]];
    }

    /**
     * In the renewal child: tell the parent until when the running job's lease
     * runs. The parent reads only when the handler has ended, so the previous
     * message is taken out again, or a long job would fill the stream.
     */
    private function reportLeaseEnd(float $leaseEndsAt): void
    {
        if ($this->leaseEndStreams === null) {
            return;
        }

        [$reader, $writer] = $this->leaseEndStreams;
        if (@fwrite($writer, pack('E', $leaseEndsAt)) !== self::LEASE_END_BYTES) {
            return;
        }
        if ($this->leaseEndReported) {
            @fread($reader, self::LEASE_END_BYTES);
        }
        $this->leaseEndReported = true;
    }

    /**
     * In the parent, once the renewal child is gone: take over the last lease end
     * it reported. A renewal whose answer it did not see does not count.
     */
    private function takeOverLeaseEnd(): void
    {
        if ($this->leaseEndStreams === null) {
            return;
        }

        $messages = str_split((string) @stream_get_contents($this->leaseEndStreams[0]), self::LEASE_END_BYTES);
        $this->leaseEndStreams = null;
        foreach ($messages as $message) {
            $value = strlen($message) === self::LEASE_END_BYTES ? unpack('E', $message) : false;
            if ($value !== false && $this->leaseRenewalJob !== null) {
                $this->leaseRenewalJob->leaseEndsAt = (float) $value[1];
            }
        }
    }

    private function assertLeaseRenewalSupport(): void
    {
        if (!function_exists('pcntl_fork')
            || !function_exists('pcntl_signal')
            || !function_exists('pcntl_sigprocmask')
            || !function_exists('pcntl_alarm')
            || !function_exists('posix_kill')
            || !function_exists('posix_setpgid')) {
            throw new RuntimeException(
                'SpooledWorker automatic lease renewal requires the pcntl and posix extensions.',
            );
        }
    }

    /** @param array<int> $previousSignalMask */
    private function configureRenewalChild(int $parentPid, array $previousSignalMask = []): void
    {
        $this->renewalChildCleanExit = false;
        // Own process group: a SIGTERM/SIGINT aimed at the worker's whole group
        // (Supervisor stopasgroup, Ctrl-C in a terminal, `kill -TERM -<pgid>`)
        // would otherwise kill this child too, and the job being drained would
        // lose lease renewal and worker heartbeat while it finishes.
        // The parent still ends this child by pid; if the parent dies instead,
        // exitIfOrphaned() makes it exit at its next wake-up without renewing.
        @posix_setpgid(0, 0);
        pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, SIG_IGN);
        pcntl_signal(SIGPIPE, SIG_IGN);
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_signal(SIGCHLD, SIG_DFL);
        foreach ([SIGTERM, SIGINT, SIGHUP, SIGQUIT] as $signal) {
            pcntl_signal($signal, fn (): never => $this->terminateRenewalChild());
        }
        pcntl_sigprocmask(SIG_SETMASK, $previousSignalMask);

        register_shutdown_function(function () use ($parentPid): void {
            if (!$this->renewalChildCleanExit && $this->isOriginalParentAlive($parentPid)) {
                posix_kill($parentPid, SIGUSR1);
            }
        });
    }

    /**
     * Child process body: keeps the running job's lease (and those of any jobs
     * claimed with it that still wait) renewed, and sends the worker heartbeat,
     * until the parent ends it. Never returns.
     *
     * The worker heartbeat has to come from here: the parent is blocked inside
     * the handler, and the scheduler marks a worker offline after two minutes
     * without one, which releases (or dead-letters) the jobs of a perfectly
     * healthy worker that is simply busy with a long job.
     *
     * @param array<ClaimedJob> $pendingJobs
     */
    private function runLeaseRenewalLoop(
        ClaimedJob $job,
        array $pendingJobs,
        int $parentPid,
        ClientOptions $baseOptions,
    ): void {
        $leaseDuration = $this->config->leaseDuration;
        $renewEverySeconds = $this->renewEverySeconds();
        $heartbeatEverySeconds = $this->workerHeartbeatIntervalSeconds();

        $startedAt = microtime(true);
        $leases = [$job->id => ['job' => $job, 'deadline' => $startedAt + $leaseDuration, 'current' => true]];
        foreach ($pendingJobs as $pendingJob) {
            $leases[$pendingJob->id] = ['job' => $pendingJob, 'deadline' => $startedAt + $leaseDuration, 'current' => false];
        }

        $giveUpAt = $job->timeoutSeconds > 0
            ? $startedAt + $job->timeoutSeconds + self::RENEWAL_TIMEOUT_GRACE_SECONDS
            : null;
        $nextRenewAt = $startedAt + $renewEverySeconds;
        $nextWorkerHeartbeatAt = max($startedAt, ($this->lastWorkerHeartbeat ?? 0.0) + $heartbeatEverySeconds);

        while (true) {
            $wakeAt = min($nextRenewAt, $nextWorkerHeartbeatAt, $giveUpAt ?? INF);
            usleep(max(1, (int) round(($wakeAt - microtime(true)) * 1_000_000)));
            $this->exitIfOrphaned($parentPid);

            if ($giveUpAt !== null && microtime(true) >= $giveUpAt) {
                // The handler is past its job timeout. The parent aborts it with
                // SIGALRM; reaching this point means it is stuck in a native call
                // that signal cannot interrupt. Stop extending the lease so the
                // server can recover the job instead of waiting on a hung process.
                $this->terminateRenewalChild();
            }

            if (microtime(true) >= $nextRenewAt) {
                $retryInSeconds = $this->renewLeases($leases, $parentPid, $baseOptions);
                // Counted from the lease, not from now: a slow answer took its share of it.
                $nextRenewAt = $retryInSeconds !== null || $leases === []
                    ? microtime(true) + ($retryInSeconds ?? $renewEverySeconds)
                    : min(array_column($leases, 'deadline')) - $leaseDuration + $renewEverySeconds;
            }

            if (microtime(true) >= $nextWorkerHeartbeatAt) {
                $nextWorkerHeartbeatAt = microtime(true) + $this->sendWorkerHeartbeatFromChild(
                    $leases,
                    $baseOptions,
                    $heartbeatEverySeconds,
                );
            }
        }
    }

    /**
     * Renew every tracked lease once.
     *
     * A lost lease on the running job signals the parent (SIGUSR1) and ends the
     * child; a lost lease on a job that is still waiting just drops it from the
     * set, so the running handler is not disturbed by a job it has not reached.
     *
     * @param array<string, array{job: ClaimedJob, deadline: float, current: bool}> $leases
     * @return float|null Seconds until the next attempt when a renewal must be retried sooner, null when all succeeded
     */
    private function renewLeases(array &$leases, int $parentPid, ClientOptions $baseOptions): ?float
    {
        $retryInSeconds = null;

        foreach ($leases as $id => $lease) {
            $job = $lease['job'];

            try {
                $remainingSeconds = $lease['deadline'] - microtime(true);
                $renewalJobs = $this->createRenewalJobsResource(
                    $this->buildRenewalClientOptions($baseOptions, $remainingSeconds),
                );
                $params = [
                    'workerId' => $this->workerId,
                    'leaseDurationSecs' => $this->config->leaseDuration,
                ];
                if ($job->leaseId !== null) {
                    $params['leaseId'] = $job->leaseId;
                }

                // The server counts from some moment between question and answer.
                $sentAt = microtime(true);
                $response = $renewalJobs->heartbeat($job->id, $params);
                $this->exitIfOrphaned($parentPid);
                $confirmed = $response['success'] ?? null;
                if ($confirmed === null) {
                    throw SpooledError::invalidResponse(200, 'it does not confirm the renewal');
                }
                if ($confirmed !== true) {
                    $this->handleLostLease($leases, $id, $parentPid);

                    continue;
                }

                $leases[$id]['deadline'] = $sentAt + $this->config->leaseDuration;
                if ($lease['current']) {
                    $this->reportLeaseEnd($leases[$id]['deadline']);
                }
            } catch (Throwable $e) {
                if (!$e instanceof SpooledError || !$e->isTemporary(true)) {
                    $this->handleLostLease($leases, $id, $parentPid);

                    continue;
                }

                $remainingMicros = (int) (($lease['deadline'] - microtime(true)) * 1_000_000);
                if ($remainingMicros <= $this->renewalSafetyMarginMicros()) {
                    $this->handleLostLease($leases, $id, $parentPid);

                    continue;
                }

                $delaySeconds = max(1, min(1_000_000, $remainingMicros - $this->renewalSafetyMarginMicros())) / 1_000_000;
                $retryInSeconds = $retryInSeconds === null ? $delaySeconds : min($retryInSeconds, $delaySeconds);
            }
        }

        return $retryInSeconds;
    }

    /**
     * @param array<string, array{job: ClaimedJob, deadline: float, current: bool}> $leases
     */
    private function handleLostLease(array &$leases, string $jobId, int $parentPid): void
    {
        if ($leases[$jobId]['current']) {
            $this->signalLeaseLoss($parentPid);
        }

        unset($leases[$jobId]);
    }

    /**
     * Send one worker heartbeat from the renewal child.
     *
     * The call is bounded so it can never starve job lease renewal: it may use
     * at most half of the time the running job's lease still has beyond the
     * safety margin. Failures are ignored here (the next attempt follows
     * shortly); a missed heartbeat is not a reason to abort the job.
     *
     * @param array<string, array{job: ClaimedJob, deadline: float, current: bool}> $leases
     * @return float Seconds until the next attempt
     */
    private function sendWorkerHeartbeatFromChild(array $leases, ClientOptions $baseOptions, float $everySeconds): float
    {
        try {
            $remainingSeconds = INF;
            foreach ($leases as $lease) {
                $remainingSeconds = min($remainingSeconds, $lease['deadline'] - microtime(true));
            }

            $budget = min($baseOptions->requestTimeout, ($remainingSeconds - $this->renewalSafetyMarginSeconds()) / 2);
            if ($budget < self::MIN_WORKER_HEARTBEAT_BUDGET_SECONDS) {
                // The lease is about to need renewing; let that go first.
                return min($everySeconds, 0.25);
            }

            $workers = $this->createRenewalWorkersResource($this->renewalClientOptions($baseOptions, $budget));
            $workers->heartbeat((string) $this->workerId, [
                'currentJobs' => count($this->activeJobs),
                'status' => 'healthy',
            ]);

            return $everySeconds;
        } catch (Throwable) {
            return min($everySeconds, self::WORKER_HEARTBEAT_RETRY_SECONDS);
        }
    }

    protected function createRenewalJobsResource(ClientOptions $options): JobsResource
    {
        return (new SpooledClient($options))->jobs;
    }

    protected function createRenewalWorkersResource(ClientOptions $options): WorkersResource
    {
        return (new SpooledClient($options))->workers;
    }

    private function buildRenewalClientOptions(ClientOptions $baseOptions, float $remainingSeconds): ClientOptions
    {
        $requestBudget = $remainingSeconds - $this->renewalSafetyMarginSeconds();
        if ($requestBudget <= 0) {
            throw new TimeoutError('Insufficient lease time remains for a safe renewal request.');
        }

        return $this->renewalClientOptions($baseOptions, $requestBudget);
    }

    /**
     * Options for a request made from the renewal child: no retries and no
     * circuit breaker (the child's own loop decides when to try again, against
     * the lease clock), and a timeout that fits the given time budget.
     */
    private function renewalClientOptions(ClientOptions $baseOptions, float $requestBudget): ClientOptions
    {
        $requestTimeout = min($baseOptions->requestTimeout, $requestBudget);

        return $baseOptions->with([
            'connectTimeout' => min($baseOptions->connectTimeout, $requestTimeout),
            'requestTimeout' => $requestTimeout,
            'retry' => RetryConfig::disabled(),
            'circuitBreaker' => CircuitBreakerConfig::disabled(),
            'logger' => new NullLogger(),
        ]);
    }

    /**
     * Seconds between two renewals. Never so late that the request would fall into
     * the safety margin, where none is sent any more: the lease would be given up
     * without a single renewal.
     */
    private function renewEverySeconds(): float
    {
        $leaseDuration = $this->config->leaseDuration;

        return max(0.000001, min(
            $leaseDuration * min($this->config->heartbeatFraction, self::MAX_RENEWAL_FRACTION),
            $leaseDuration - 2 * $this->renewalSafetyMarginSeconds(),
        ));
    }

    private function renewalSafetyMarginSeconds(): float
    {
        return min(
            self::MAX_RENEWAL_SAFETY_SECONDS,
            max(self::MIN_RENEWAL_SAFETY_SECONDS, $this->config->leaseDuration * self::RENEWAL_SAFETY_FRACTION),
        );
    }

    private function renewalSafetyMarginMicros(): int
    {
        return (int) round($this->renewalSafetyMarginSeconds() * 1_000_000);
    }

    private function exitIfOrphaned(int $parentPid): void
    {
        if (!$this->isOriginalParentAlive($parentPid)) {
            $this->terminateRenewalChild();
        }
    }

    private function isOriginalParentAlive(int $parentPid): bool
    {
        return posix_getppid() === $parentPid && posix_kill($parentPid, 0);
    }

    private function signalLeaseLoss(int $parentPid): never
    {
        if ($this->isOriginalParentAlive($parentPid)) {
            posix_kill($parentPid, SIGUSR1);
        }

        $this->terminateRenewalChild();
    }

    private function terminateRenewalChild(): never
    {
        $this->renewalChildCleanExit = true;
        if (!posix_kill(posix_getpid(), SIGKILL)) {
            $this->renewalChildCleanExit = false;

            throw new RuntimeException('Unable to terminate lease renewal child.');
        }

        throw new RuntimeException('Lease renewal child remained alive after SIGKILL.');
    }

    private function stopLeaseRenewal(): void
    {
        $pid = $this->leaseRenewalPid;
        $this->leaseRenewalPid = null;

        if ($pid !== null) {
            $result = $this->waitForRenewalChildOnce($pid);
            if ($result === 0) {
                posix_kill($pid, SIGTERM);
                $result = $this->waitForRenewalChild($pid, self::CHILD_STOP_GRACE_SECONDS);
            }
            if ($result === 0) {
                posix_kill($pid, SIGKILL);
                $result = $this->waitForRenewalChild($pid, self::CHILD_STOP_GRACE_SECONDS);
            }
            if ($result === 0) {
                $this->unreapedRenewalPids[$pid] = true;
                $this->logger->warning("[SpooledWorker] Unable to reap lease renewal child {$pid}");
            }
        }

        $this->takeOverLeaseEnd();
        $this->leaseRenewalJob = null;
        $this->reapRenewalChildren();
        $this->restoreLeaseLossHandler();
    }

    private function reapRenewalChildren(): void
    {
        foreach (array_keys($this->unreapedRenewalPids) as $pid) {
            $result = $this->waitForRenewalChildOnce($pid);
            if ($result !== 0) {
                unset($this->unreapedRenewalPids[$pid]);
            }
        }
    }

    private function waitForRenewalChild(int $pid, float $timeoutSeconds): int
    {
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            $result = $this->waitForRenewalChildOnce($pid);
            if ($result !== 0) {
                return $result;
            }
            usleep(self::CHILD_WAIT_POLL_MICROS);
        } while (microtime(true) < $deadline);

        return 0;
    }

    private function waitForRenewalChildOnce(int $pid): int
    {
        do {
            $result = pcntl_waitpid($pid, $status, WNOHANG);
        } while ($result === -1 && pcntl_get_last_error() === PCNTL_EINTR);

        return $result;
    }

    private function restoreLeaseLossHandler(): void
    {
        if ($this->previousLeaseLossHandler !== null && function_exists('pcntl_signal')) {
            pcntl_signal(SIGUSR1, $this->previousLeaseLossHandler);
            $this->previousLeaseLossHandler = null;
        }
        if ($this->previousAsyncSignals !== null && function_exists('pcntl_async_signals')) {
            pcntl_async_signals($this->previousAsyncSignals);
            $this->previousAsyncSignals = null;
        }
    }

    private function reportWorkerError(Throwable $error, ClaimedJob $job, string $operation): void
    {
        $this->logger->error("[SpooledWorker] Failed to {$operation} job {$job->id}: {$error->getMessage()}", [
            'operation' => $operation,
            'jobId' => $job->id,
            'queueName' => $job->queueName,
            'leaseId' => $job->leaseId,
            'exception' => $error,
        ]);
        $this->emit(WorkerEvent::ERROR->value, [
            'error' => $error,
            'operation' => $operation,
            'jobId' => $job->id,
            'queueName' => $job->queueName,
            'leaseId' => $job->leaseId,
        ]);
    }

    private function workerHeartbeatIntervalSeconds(): float
    {
        return max(self::MIN_WORKER_HEARTBEAT_INTERVAL_SECONDS, $this->config->heartbeatInterval / 1000);
    }

    /**
     * Send worker heartbeat if interval elapsed.
     *
     * @param float|null $budget Seconds it may take, without retries; null for the client's own settings
     * @return bool Whether one was sent and accepted
     */
    private function maybeWorkerHeartbeat(?float $budget = null): bool
    {
        if (!$this->workerId || ($budget !== null && $budget < self::MIN_WORKER_HEARTBEAT_BUDGET_SECONDS)) {
            return false;
        }

        $now = $this->settleClock();
        $interval = $this->workerHeartbeatIntervalSeconds();

        if ($this->lastWorkerHeartbeat !== null && ($now - $this->lastWorkerHeartbeat) < $interval) {
            return false;
        }

        try {
            $workers = $budget === null
                ? $this->client->workers
                : $this->createRenewalWorkersResource($this->renewalClientOptions(
                    $this->client->getOptions(),
                    min($budget, self::MAX_HEARTBEAT_BUDGET_SECONDS),
                ));
            $workers->heartbeat($this->workerId, [
                'currentJobs' => count($this->activeJobs),
                'status' => 'healthy',
            ]);
            $this->lastWorkerHeartbeat = $now;

            return true;
        } catch (Throwable $e) {
            $this->debug("Worker heartbeat failed: {$e->getMessage()}");
            // The call already retried; do not hammer an unreachable API on every
            // poll. Try again after a few seconds (sooner if the interval is shorter).
            $this->lastWorkerHeartbeat = $now - $interval + min($interval, self::WORKER_HEARTBEAT_RETRY_SECONDS);

            return false;
        }
    }

    /**
     * Arm the timers that can abort the handler that is about to run: the job's
     * own timeout, and (once stop() was called) the shutdown timeout.
     *
     * Both ride on one SIGALRM. The handler raised in the signal handler unwinds
     * through whatever the user's code is doing, as the lease-loss signal
     * already does. A handler blocked inside a native call (curl_exec without a
     * timeout, a blocking socket read) only sees it once that call returns.
     */
    private function beginHandlerGuard(ClaimedJob $job): void
    {
        $this->nextTimeoutAbort = $job->timeoutSeconds > 0 ? microtime(true) + $job->timeoutSeconds : null;
        $this->lastShutdownAbort = null;
        $this->abort = null;
        $this->previousAlarmHandler = pcntl_signal_get_handler(SIGALRM);
        pcntl_signal(SIGALRM, function (): void {
            $this->onHandlerAlarm();
        });
        $this->handlerRunning = true;
        $this->rearmHandlerAlarm();
    }

    /** @return JobTimeoutError|ShutdownTimeoutError|null The abort that was raised in the handler, if any */
    private function endHandlerGuard(): JobTimeoutError|ShutdownTimeoutError|null
    {
        $this->handlerRunning = false;
        $abort = $this->abort;
        $this->nextTimeoutAbort = null;
        $this->abort = null;
        pcntl_alarm(0);

        if ($this->previousAlarmHandler !== null) {
            pcntl_signal(SIGALRM, $this->previousAlarmHandler);
            $this->previousAlarmHandler = null;
        }

        return $abort;
    }

    /**
     * (Re)schedule the alarm for the earliest deadline that applies. SIGALRM has
     * whole-second resolution, so it may fire up to a second after the deadline.
     */
    private function rearmHandlerAlarm(): void
    {
        $deadlines = array_filter([$this->nextTimeoutAbort, $this->nextShutdownAbort()], static fn (?float $d): bool => $d !== null);
        if ($deadlines === []) {
            pcntl_alarm(0);

            return;
        }

        pcntl_alarm(max(1, (int) ceil(min($deadlines) - microtime(true))));
    }

    private function shutdownDeadline(): ?float
    {
        return $this->stopRequestedAt === null
            ? null
            : $this->stopRequestedAt + $this->config->shutdownTimeout / 1000;
    }

    private function nextShutdownAbort(): ?float
    {
        return $this->lastShutdownAbort !== null
            ? $this->lastShutdownAbort + $this->config->leaseDuration
            : $this->shutdownDeadline();
    }

    /**
     * SIGALRM handler: abort the running handler once a deadline has passed.
     *
     * The alarm stays armed. A handler that catches everything goes on after the
     * abort, and one that is still running a lease length later may work beside
     * the next owner of the job: it is aborted again.
     */
    private function onHandlerAlarm(): void
    {
        if (!$this->handlerRunning) {
            return;
        }

        $now = microtime(true);
        $raise = null;
        if ($this->nextTimeoutAbort !== null && $now >= $this->nextTimeoutAbort) {
            $this->nextTimeoutAbort = $now + $this->config->leaseDuration;
            $raise = new JobTimeoutError('Job timeout exceeded');
        } elseif (($this->nextShutdownAbort() ?? INF) <= $now) {
            $this->lastShutdownAbort = $now;
            $raise = new ShutdownTimeoutError('Worker shutdown timeout');
        }

        // Also when it woke before any deadline (second rounding, or a deadline
        // that moved): wait for the rest.
        $this->rearmHandlerAlarm();

        if ($raise !== null) {
            $this->abort ??= $raise;

            throw $raise;
        }
    }

    /**
     * Run pending signal handlers. Needed when the application registered
     * pcntl_signal() handlers without enabling async signals: PHP then only runs
     * them when asked.
     */
    private function dispatchSignals(): void
    {
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
    }

    /**
     * Cleanup on shutdown.
     */
    private function cleanup(): void
    {
        $this->stopLeaseRenewal();
        $this->reapRenewalChildren();

        if ($this->workerId !== null) {
            try {
                $this->client->workers->deregister($this->workerId);
                $this->debug('Worker deregistered');
            } catch (Throwable $e) {
                $this->debug("Failed to deregister worker: {$e->getMessage()}");
            }
        }

        $this->emit(WorkerEvent::STOPPED->value, [
            'workerId' => $this->workerId ?? '',
            'reason' => 'graceful',
            'completedJobs' => $this->completedJobs,
            'failedJobs' => $this->failedJobs,
        ]);

        $this->workerId = null;
        if ($this->state !== WorkerState::ERROR) {
            $this->state = WorkerState::STOPPED;
        }
    }

    /**
     * Emit an event.
     *
     * @param array<string, mixed> $data
     */
    private function emit(string $event, array $data): void
    {
        if (!isset($this->eventHandlers[$event])) {
            return;
        }

        foreach ($this->eventHandlers[$event] as $handler) {
            try {
                $handler($data);
            } catch (Throwable $e) {
                $this->debug("Event handler error for {$event}: {$e->getMessage()}");
            }
        }
    }

    /**
     * The clock of an acknowledgement and of stop(), in seconds.
     *
     * @internal
     */
    protected function settleClock(): float
    {
        return microtime(true);
    }

    /** @internal */
    protected function settleWait(float $seconds): void
    {
        usleep((int) ($seconds * 1_000_000));
    }

    /**
     * Debug log.
     */
    private function debug(string $message): void
    {
        $this->logger->debug("[SpooledWorker] {$message}");
    }

    /**
     * Wait for the poll interval, or longer when the server asked for it.
     */
    private function pause(?float $retryAfterSeconds = null): void
    {
        $interval = $this->config->pollInterval > 0 ? $this->config->pollInterval : self::MIN_POLL_INTERVAL_MILLIS;

        $this->sleep(max($interval, (int) (min($retryAfterSeconds ?? 0.0, self::MAX_CLAIM_WAIT_SECONDS) * 1000)));
    }

    /**
     * Sleep for milliseconds, in short slices so a stop request is noticed
     * promptly and pending signal handlers get to run.
     */
    private function sleep(int $ms): void
    {
        $deadline = microtime(true) + $ms / 1000;

        while (($remaining = $deadline - microtime(true)) > 0) {
            usleep((int) min(self::IDLE_SLICE_MICROS, $remaining * 1_000_000));
            $this->dispatchSignals();

            if ($this->state !== WorkerState::RUNNING) {
                return;
            }
        }
    }
}
