<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Worker;

use Closure;
use Exception;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use RuntimeException;
use Spooled\Config\ClientOptions;
use Spooled\Errors\CircuitBreakerOpenError;
use Spooled\Errors\ConflictError;
use Spooled\Errors\NetworkError;
use Spooled\Errors\NotFoundError;
use Spooled\Errors\RateLimitError;
use Spooled\Errors\ServerError;
use Spooled\Errors\SpooledError;
use Spooled\Http\HttpClient;
use Spooled\Resources\BaseResource;
use Spooled\Resources\JobsResource;
use Spooled\Resources\WorkersResource;
use Spooled\SpooledClient;
use Spooled\Types\ClaimedJob;
use Spooled\Version;
use Spooled\Worker\JobContext;
use Spooled\Worker\JobTimeoutError;
use Spooled\Worker\ShutdownTimeoutError;
use Spooled\Worker\SpooledWorker;
use Spooled\Worker\WorkerState;
use stdClass;
use Stringable;
use Throwable;

final class CallbackHttpClient extends HttpClient
{
    /** @param callable(string, ?array<string, mixed>): array<string, mixed> $responder */
    public function __construct(private readonly mixed $responder)
    {
    }

    /** @return array<string, mixed> */
    public function post(
        string $path,
        ?array $body = null,
        array $query = [],
        array $headers = [],
        bool $skipApiPrefix = false,
        bool $forceRetry = false,
    ): array {
        return ($this->responder)($path, $body);
    }

    /** @var list<string> Paths of the calls made without the client's own retries */
    public array $once = [];

    /** @return array<string, mixed> */
    public function postOnce(string $path, array $body): array
    {
        $this->once[] = $path;

        return ($this->responder)($path, $body);
    }

    /** @var list<float> Time limits of the calls made with one */
    public array $limits = [];

    /** @return array<string, mixed> */
    public function postWithin(string $path, array $body, float $seconds): array
    {
        $this->limits[] = $seconds;

        return ($this->responder)($path, $body);
    }

    /** @return array<string, mixed> */
    public function get(string $path, array $query = [], array $headers = [], bool $skipApiPrefix = false): array
    {
        return ($this->responder)($path, null);
    }
}

final class TestSpooledWorker extends SpooledWorker
{
    /** @var callable(string, ?array<string, mixed>): array<string, mixed>|null */
    public mixed $renewalResponder = null;

    public ?string $renewalOptionsFile = null;

    /** File the renewal child appends its worker heartbeats to (the child cannot share memory). */
    public ?string $workerHeartbeatFile = null;

    /** Make every worker heartbeat from the renewal child fail, as an unreachable API would. */
    public bool $failWorkerHeartbeats = false;

    /** Seconds on a clock that only a wait moves; null for the real one. */
    public ?float $clock = null;

    /** @var list<array{float, float}> When a worker heartbeat was sent beside an acknowledgement, and its time limit */
    public array $heartbeats = [];

    /** Called after each wait on that clock. */
    public ?Closure $onNap = null;

    protected function settleClock(): float
    {
        return $this->clock ?? parent::settleClock();
    }

    protected function settleWait(float $seconds): void
    {
        if ($this->clock === null) {
            parent::settleWait($seconds);
        } else {
            $this->clock += $seconds;
            ($this->onNap)?->__invoke();
        }
    }

    protected function createRenewalWorkersResource(ClientOptions $options): WorkersResource
    {
        $file = $this->workerHeartbeatFile;
        $fail = $this->failWorkerHeartbeats;
        if ($this->clock !== null) {
            $this->heartbeats[] = [$this->clock, $options->requestTimeout];
        }

        return new WorkersResource(new CallbackHttpClient(
            static function (string $path, ?array $body) use ($file, $fail): array {
                if ($fail) {
                    throw new \Spooled\Errors\NetworkError('connection refused');
                }
                if ($file !== null) {
                    file_put_contents($file, json_encode(['path' => $path, 'body' => $body]) . "\n", FILE_APPEND);
                }

                return ['success' => true];
            },
        ));
    }

    protected function createRenewalJobsResource(ClientOptions $options): JobsResource
    {
        if ($this->renewalOptionsFile !== null) {
            file_put_contents($this->renewalOptionsFile, json_encode([
                'connectTimeout' => $options->connectTimeout,
                'requestTimeout' => $options->requestTimeout,
                'maxRetries' => $options->retry->maxRetries,
                'circuitBreakerEnabled' => $options->circuitBreaker->enabled,
                'transportId' => uniqid('', true),
            ]) . "\n", FILE_APPEND);
        }

        return new JobsResource(new CallbackHttpClient(
            $this->renewalResponder ?? static fn (): array => ['success' => true],
        ));
    }
}

final class RecordingLogger extends AbstractLogger
{
    /** @var array<array{level: string, message: string}> */
    public array $records = [];

    public function log($level, Stringable|string $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
    }
}

#[CoversClass(SpooledWorker::class)]
final class SpooledWorkerTest extends TestCase
{
    /** @var array<array{path: string, body: array<string, mixed>|null}> */
    private array $posts = [];

    /**
     * @param array<string, mixed> $options
     * @param callable(string, ?array<string, mixed>): array<string, mixed>|null $responder
     */
    private function createWorker(
        array $options = [],
        ?callable $responder = null,
        ?LoggerInterface $logger = null,
    ): TestSpooledWorker {
        $this->posts = [];

        $httpClient = new CallbackHttpClient(
            function (string $path, ?array $body = null) use ($responder): array {
                $this->posts[] = ['path' => $path, 'body' => $body];

                if ($path === 'workers/register' && $responder === null) {
                    return ['id' => 'worker-1'];
                }

                return $responder?->__invoke($path, $body) ?? ['success' => true];
            },
        );

        $effectiveLogger = $logger ?? new NullLogger();
        $clientReflection = new ReflectionClass(SpooledClient::class);
        $client = $clientReflection->newInstanceWithoutConstructor();
        $clientReflection->getProperty('jobs')->setValue($client, new JobsResource($httpClient));
        $clientReflection->getProperty('workers')->setValue($client, new WorkersResource($httpClient));
        $clientReflection->getProperty('logger')->setValue($client, $effectiveLogger);
        $clientReflection->getProperty('options')->setValue($client, new ClientOptions(
            baseUrl: 'http://127.0.0.1:1',
            connectTimeout: 10,
            requestTimeout: 30,
            logger: $effectiveLogger,
        ));

        $worker = new TestSpooledWorker(
            $client,
            array_merge(['queueName' => 'test-queue'], $options),
            $effectiveLogger,
        );

        $worker->renewalResponder = $responder;

        $workerReflection = new ReflectionClass(SpooledWorker::class);
        $workerReflection->getProperty('workerId')->setValue($worker, 'worker-1');

        return $worker;
    }

    private function claimedJob(?string $leaseId, string $id = 'job-123', int $timeoutSeconds = 300): ClaimedJob
    {
        return new ClaimedJob(
            id: $id,
            queueName: 'test-queue',
            payload: ['key' => 'value'],
            retryCount: 0,
            maxRetries: 3,
            timeoutSeconds: $timeoutSeconds,
            leaseExpiresAt: null,
            leaseId: $leaseId,
        );
    }

    /**
     * Responder for a full start() run: registers as worker-1, hands out the
     * given claim responses in order and then empty claims, acks with success.
     *
     * @param array<int, array<string, mixed>> $jobs Raw claim payloads, one claim response each
     * @return callable(string, ?array<string, mixed>): array<string, mixed>
     */
    private function lifecycleResponder(array $jobs, ?callable $onClaim = null, ?callable $onRegister = null): callable
    {
        $claims = 0;

        return function (string $path, ?array $body) use (&$claims, $jobs, $onClaim, $onRegister): array {
            if ($path === 'workers/register') {
                if ($onRegister !== null) {
                    $onRegister();
                }

                return ['id' => 'worker-1'];
            }
            if ($path === 'jobs/claim') {
                $claims++;
                if ($onClaim !== null) {
                    $onClaim($claims, $body);
                }

                return ['jobs' => $jobs[$claims - 1] ?? []];
            }

            return ['success' => true];
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function rawJob(string $id = 'job-1', int $timeoutSeconds = 300): array
    {
        return [
            'id' => $id,
            'queueName' => 'test-queue',
            'payload' => ['n' => 1],
            'retryCount' => 0,
            'maxRetries' => 3,
            'timeoutSeconds' => $timeoutSeconds,
            'leaseId' => "lease-{$id}",
        ];
    }

    /**
     * Keep a handler busy until the renewal child has written that many lines. A
     * fixed time was too short on a busy machine.
     */
    private function waitForLines(string $file, int $lines): void
    {
        $giveUpAt = microtime(true) + 20;
        while (substr_count((string) file_get_contents($file), "\n") < $lines && microtime(true) < $giveUpAt) {
            usleep(20_000);
        }
    }

    /**
     * start() normally moves the worker to RUNNING; tests that drive processJob /
     * processClaimedJobs directly do it by hand.
     */
    private function markRunning(SpooledWorker $worker): void
    {
        (new ReflectionClass(SpooledWorker::class))->getProperty('state')
            ->setValue($worker, WorkerState::RUNNING);
    }

    /**
     * @return array<int, string>
     */
    private function postedPaths(): array
    {
        return array_values(array_filter(
            array_column($this->posts, 'path'),
            static fn (string $path): bool => !str_ends_with($path, '/heartbeat'),
        ));
    }

    private function invokePrivate(SpooledWorker $worker, string $method, mixed ...$args): mixed
    {
        return (new ReflectionClass(SpooledWorker::class))
            ->getMethod($method)
            ->invoke($worker, ...$args);
    }

    #[Test]
    public function it_echoes_lease_id_on_complete(): void
    {
        $worker = $this->createWorker();

        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), ['ok' => true]);

        $this->assertCount(1, $this->posts);
        $this->assertSame('jobs/job-123/complete', $this->posts[0]['path']);
        $this->assertSame('worker-1', $this->posts[0]['body']['workerId']);
        $this->assertSame('lease-abc', $this->posts[0]['body']['leaseId']);
    }

    #[Test]
    public function a_scalar_handler_result_is_sent_as_the_result_itself(): void
    {
        // A non-array return used to be wrapped as {"result": <value>}, so a
        // handler that returned "done" was stored as an object. Arrays and
        // objects are still sent unchanged. Null stays null.
        $worker = $this->createWorker();
        $completed = [];
        $worker->on('job:completed', static function (array $event) use (&$completed): void {
            $completed[] = $event['result'];
        });

        $object = new stdClass();
        $object->sent = true;

        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), 'done');
        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), 42);
        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), false);
        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), 0);
        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), '');
        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), ['ok' => true]);
        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), $object);
        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), null);

        $this->assertSame('done', $this->posts[0]['body']['result']);
        $this->assertSame(42, $this->posts[1]['body']['result']);
        $this->assertFalse($this->posts[2]['body']['result']);
        $this->assertSame(0, $this->posts[3]['body']['result']);
        $this->assertSame('', $this->posts[4]['body']['result']);
        $this->assertSame(['ok' => true], $this->posts[5]['body']['result']);
        $this->assertSame($object, $this->posts[6]['body']['result']);
        $this->assertNull($this->posts[7]['body']['result']);
        $this->assertSame(['done', 42, false, 0, '', ['ok' => true], $object, null], $completed);
    }

    #[Test]
    public function an_unencodable_handler_result_fails_the_job(): void
    {
        $worker = $this->createWorker();

        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), NAN);
        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc', 'job-456'), ['value' => INF]);

        $this->assertCount(2, $this->posts);
        $this->assertSame('jobs/job-123/fail', $this->posts[0]['path']);
        $this->assertSame('jobs/job-456/fail', $this->posts[1]['path']);
        $this->assertStringContainsString('cannot be JSON-encoded', $this->posts[0]['body']['error']);
        $this->assertStringContainsString('cannot be JSON-encoded', $this->posts[1]['body']['error']);
        $this->assertSame('lease-abc', $this->posts[0]['body']['leaseId']);
        $this->assertSame(0, $worker->getCompletedJobs());
        $this->assertSame(2, $worker->getFailedJobs());
    }

    #[Test]
    public function it_echoes_lease_id_on_fail(): void
    {
        $worker = $this->createWorker();

        $this->invokePrivate($worker, 'failJob', $this->claimedJob('lease-abc'), 'boom');

        $this->assertCount(1, $this->posts);
        $this->assertSame('jobs/job-123/fail', $this->posts[0]['path']);
        $this->assertSame('worker-1', $this->posts[0]['body']['workerId']);
        $this->assertSame('boom', $this->posts[0]['body']['error']);
        $this->assertSame('lease-abc', $this->posts[0]['body']['leaseId']);
    }

    #[Test]
    public function it_omits_lease_id_when_claim_did_not_return_one(): void
    {
        $worker = $this->createWorker();

        $this->invokePrivate($worker, 'completeJob', $this->claimedJob(null), null);
        $this->invokePrivate($worker, 'failJob', $this->claimedJob(null), 'boom');

        $this->assertCount(2, $this->posts);
        $this->assertArrayNotHasKey('leaseId', $this->posts[0]['body']);
        $this->assertArrayNotHasKey('leaseId', $this->posts[1]['body']);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function it_renews_a_lease_while_a_synchronous_handler_is_running(): void
    {
        $heartbeatFile = tempnam(sys_get_temp_dir(), 'spooled-heartbeats-');
        $optionsFile = tempnam(sys_get_temp_dir(), 'spooled-renew-options-');
        $this->assertNotFalse($heartbeatFile);
        $this->assertNotFalse($optionsFile);

        try {
            $worker = $this->createWorker(
                ['leaseDuration' => 5, 'heartbeatFraction' => 0.02],
                function (string $path, ?array $body) use ($heartbeatFile): array {
                    if (str_ends_with($path, '/heartbeat')) {
                        file_put_contents($heartbeatFile, json_encode($body) . "\n", FILE_APPEND);
                    }

                    return ['success' => true];
                },
            );
            $this->assertInstanceOf(TestSpooledWorker::class, $worker);
            $worker->renewalOptionsFile = $optionsFile;
            $worker->process(function () use ($heartbeatFile): array {
                $this->waitForLines($heartbeatFile, 3);

                return ['ok' => true];
            });

            $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-current'));

            $heartbeats = file($heartbeatFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $this->assertNotFalse($heartbeats);
            $this->assertGreaterThanOrEqual(2, count($heartbeats));
            foreach ($heartbeats as $heartbeat) {
                $body = json_decode($heartbeat, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('worker-1', $body['workerId']);
                $this->assertSame(5, $body['leaseDurationSecs']);
                $this->assertSame('lease-current', $body['leaseId']);
            }

            $renewalOptions = file($optionsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $this->assertNotFalse($renewalOptions);
            $this->assertGreaterThanOrEqual(2, count($renewalOptions));
            $transportIds = [];
            foreach ($renewalOptions as $serializedOptions) {
                $options = json_decode($serializedOptions, true, flags: JSON_THROW_ON_ERROR);
                $this->assertGreaterThan(0, $options['requestTimeout']);
                $this->assertLessThan(4.6, $options['requestTimeout']);
                $this->assertLessThanOrEqual($options['requestTimeout'], $options['connectTimeout']);
                $this->assertSame(0, $options['maxRetries']);
                $this->assertFalse($options['circuitBreakerEnabled']);
                $transportIds[] = $options['transportId'];
            }
            $this->assertCount(count($transportIds), array_unique($transportIds));
            $this->assertSame(1, $worker->getCompletedJobs());
            $this->assertSame(0, $worker->getActiveJobCount());
        } finally {
            @unlink($heartbeatFile);
            @unlink($optionsFile);
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function it_cancels_the_handler_and_does_not_settle_after_lease_expiry(): void
    {
        $logger = new RecordingLogger();
        $errors = [];
        $worker = $this->createWorker(
            ['leaseDuration' => 5, 'heartbeatFraction' => 0.02],
            static function (string $path): array {
                if (str_ends_with($path, '/heartbeat')) {
                    throw new ConflictError('lease expired', 'LEASE_EXPIRED');
                }

                return ['success' => true];
            },
            $logger,
        );
        $worker->on('error', static function (array $event) use (&$errors): void {
            $errors[] = $event;
        });
        $worker->process(static function (): array {
            sleep(2);

            return ['should-not-complete' => true];
        });

        $this->invokePrivate($worker, 'processJob', $this->claimedJob('stale-lease'));

        $this->assertSame(0, $worker->getCompletedJobs());
        $this->assertSame(0, $worker->getFailedJobs());
        $this->assertSame(0, $worker->getActiveJobCount());
        $this->assertCount(1, $errors);
        $this->assertSame('renew', $errors[0]['operation']);
        $this->assertSame('stale-lease', $errors[0]['leaseId']);
        $this->assertNotEmpty($logger->records);
        $this->assertSame([], array_filter(
            $this->posts,
            static fn (array $post): bool => str_ends_with($post['path'], '/complete') || str_ends_with($post['path'], '/fail'),
        ));
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function renewal_child_termination_is_clean_and_does_not_signal_the_parent(): void
    {
        $worker = $this->createWorker();
        $parentSignalled = false;
        $previousHandler = pcntl_signal_get_handler(SIGUSR1);
        $previousAsyncSignals = pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, static function () use (&$parentSignalled): void {
            $parentSignalled = true;
        });

        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);

        try {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                fclose($sockets[0]);
                $this->invokePrivate($worker, 'configureRenewalChild', posix_getppid());
                fwrite($sockets[1], 'ready');
                fclose($sockets[1]);
                while (true) {
                    usleep(100_000);
                }
            }

            fclose($sockets[1]);
            $this->assertSame('ready', stream_get_contents($sockets[0]));
            fclose($sockets[0]);
            posix_kill($pid, SIGTERM);
            $this->assertSame($pid, pcntl_waitpid($pid, $status));
            usleep(20_000);

            $this->assertTrue(pcntl_wifsignaled($status));
            $this->assertSame(SIGKILL, pcntl_wtermsig($status));
            $this->assertFalse($parentSignalled);
        } finally {
            pcntl_signal(SIGUSR1, $previousHandler);
            pcntl_async_signals($previousAsyncSignals);
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function renewal_child_exits_when_its_original_parent_identity_no_longer_matches(): void
    {
        $worker = $this->createWorker();
        $parentSignalled = false;
        $previousHandler = pcntl_signal_get_handler(SIGUSR1);
        $previousAsyncSignals = pcntl_async_signals(true);
        pcntl_signal(SIGUSR1, static function () use (&$parentSignalled): void {
            $parentSignalled = true;
        });

        try {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                $this->invokePrivate($worker, 'configureRenewalChild', posix_getppid());
                $this->invokePrivate($worker, 'exitIfOrphaned', posix_getppid() + 1);
            }

            $this->assertSame($pid, pcntl_waitpid($pid, $status));
            usleep(20_000);
            $this->assertTrue(pcntl_wifsignaled($status));
            $this->assertSame(SIGKILL, pcntl_wtermsig($status));
            $this->assertFalse($parentSignalled);
        } finally {
            pcntl_signal(SIGUSR1, $previousHandler);
            pcntl_async_signals($previousAsyncSignals);
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function it_escalates_and_reaps_an_uncooperative_renewal_child(): void
    {
        $worker = $this->createWorker();
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        if ($pid === 0) {
            fclose($sockets[0]);
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, SIG_IGN);
            fwrite($sockets[1], 'ready');
            fclose($sockets[1]);
            while (true) {
                usleep(100_000);
            }
        }

        fclose($sockets[1]);
        $this->assertSame('ready', stream_get_contents($sockets[0]));
        fclose($sockets[0]);
        (new ReflectionClass(SpooledWorker::class))->getProperty('leaseRenewalPid')->setValue($worker, $pid);
        $startedAt = microtime(true);
        $this->invokePrivate($worker, 'stopLeaseRenewal');
        $elapsed = microtime(true) - $startedAt;

        $this->assertLessThan(10.0, $elapsed);
        $this->assertSame(-1, pcntl_waitpid($pid, $status, WNOHANG));
        $this->assertSame([], (new ReflectionClass(SpooledWorker::class))
            ->getProperty('unreapedRenewalPids')
            ->getValue($worker));
    }

    #[Test]
    public function it_emits_error_not_success_when_completion_is_rejected(): void
    {
        $logger = new RecordingLogger();
        $completed = [];
        $errors = [];
        $worker = $this->createWorker([], static fn (): array => ['success' => false], $logger);
        $worker->on('job:completed', static function (array $event) use (&$completed): void {
            $completed[] = $event;
        });
        $worker->on('error', static function (array $event) use (&$errors): void {
            $errors[] = $event;
        });

        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-abc'), ['ok' => true]);

        $this->assertSame(0, $worker->getCompletedJobs());
        $this->assertSame([], $completed);
        $this->assertCount(1, $errors);
        $this->assertSame('complete', $errors[0]['operation']);
        $this->assertSame('error', $logger->records[0]['level']);
    }

    #[Test]
    public function it_emits_error_not_failed_when_failure_settlement_is_rejected(): void
    {
        $logger = new RecordingLogger();
        $failed = [];
        $errors = [];
        $worker = $this->createWorker([], static fn (): never => throw new RuntimeException('rejected'), $logger);
        $worker->on('job:failed', static function (array $event) use (&$failed): void {
            $failed[] = $event;
        });
        $worker->on('error', static function (array $event) use (&$errors): void {
            $errors[] = $event;
        });

        $this->invokePrivate($worker, 'failJob', $this->claimedJob('lease-abc'), 'handler failed');

        $this->assertSame(0, $worker->getFailedJobs());
        $this->assertSame([], $failed);
        $this->assertCount(1, $errors);
        $this->assertSame('fail', $errors[0]['operation']);
        $this->assertSame('error', $logger->records[0]['level']);
    }

    #[Test]
    public function package_version_is_the_default_http_and_worker_version(): void
    {
        $this->assertSame('1.9.2', Version::VERSION);
        $this->assertSame(Version::USER_AGENT, ClientOptions::DEFAULT_USER_AGENT);
    }

    // --- SDKGP-19: claim only what will run now; renew every claimed job ---

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function it_claims_one_job_per_poll_whatever_the_concurrency(): void
    {
        $ref = new stdClass();
        $limits = [];
        $worker = $this->createWorker(
            ['concurrency' => 5, 'pollInterval' => 10, 'shutdownTimeout' => 1000],
            $this->lifecycleResponder([], function (int $claim, ?array $body) use (&$limits, $ref): void {
                $limits[] = $body['limit'];
                if ($claim >= 2) {
                    $ref->worker->stop();
                }
            }),
        );
        $ref->worker = $worker;
        $worker->process(static fn (): array => []);

        $worker->start();

        // Claiming min(5, 10) jobs for a serial runner parked 4 of them on a
        // lease that expires while they wait.
        $this->assertSame([1, 1], $limits);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function it_keeps_the_leases_of_claimed_jobs_that_are_still_waiting_alive(): void
    {
        $heartbeatFile = tempnam(sys_get_temp_dir(), 'spooled-pending-');
        $this->assertNotFalse($heartbeatFile);

        try {
            $worker = $this->createWorker(
                ['leaseDuration' => 5, 'heartbeatFraction' => 0.02],
                function (string $path, ?array $body) use ($heartbeatFile): array {
                    if (str_ends_with($path, '/heartbeat')) {
                        file_put_contents($heartbeatFile, $path . "\n", FILE_APPEND);
                    }

                    return ['success' => true];
                },
            );
            $runs = 0;
            $worker->process(function () use (&$runs, $heartbeatFile): array {
                // Only the first handler is slow; job-2 and job-3 wait behind it.
                if ($runs++ === 0) {
                    $this->waitForLines($heartbeatFile, 9);
                }

                return ['ok' => true];
            });

            $this->markRunning($worker);
            $this->invokePrivate($worker, 'processClaimedJobs', [
                $this->claimedJob('lease-1', 'job-1'),
                $this->claimedJob('lease-2', 'job-2'),
                $this->claimedJob('lease-3', 'job-3'),
            ]);

            $heartbeats = array_count_values(file($heartbeatFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
            $this->assertGreaterThanOrEqual(2, $heartbeats['jobs/job-1/heartbeat'] ?? 0);
            $this->assertGreaterThanOrEqual(2, $heartbeats['jobs/job-2/heartbeat'] ?? 0);
            $this->assertGreaterThanOrEqual(2, $heartbeats['jobs/job-3/heartbeat'] ?? 0);
            $this->assertSame(3, $worker->getCompletedJobs());
        } finally {
            @unlink($heartbeatFile);
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_lost_lease_on_a_waiting_job_does_not_abort_the_running_handler(): void
    {
        $worker = $this->createWorker(
            ['leaseDuration' => 5, 'heartbeatFraction' => 0.02],
            static function (string $path): array {
                if ($path === 'jobs/job-2/heartbeat') {
                    throw new ConflictError('lease expired', 'LEASE_EXPIRED');
                }

                return ['success' => true];
            },
        );
        $worker->process(static function (): array {
            usleep(400_000);

            return ['ok' => true];
        });

        $this->markRunning($worker);
        $this->invokePrivate($worker, 'processClaimedJobs', [
            $this->claimedJob('lease-1', 'job-1'),
            $this->claimedJob('lease-2', 'job-2'),
        ]);

        // job-1 was not interrupted by job-2's 409.
        $this->assertContains('jobs/job-1/complete', array_column($this->posts, 'path'));
        $this->assertSame(0, $worker->getFailedJobs());
    }

    // --- SDKGP-20: worker heartbeat while a handler runs ---

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function the_renewal_child_sends_worker_heartbeats_while_a_handler_runs(): void
    {
        $heartbeatFile = tempnam(sys_get_temp_dir(), 'spooled-worker-hb-');
        $this->assertNotFalse($heartbeatFile);

        try {
            $worker = $this->createWorker(['leaseDuration' => 5, 'heartbeatFraction' => 0.02, 'heartbeatInterval' => 200]);
            $this->assertInstanceOf(TestSpooledWorker::class, $worker);
            $worker->workerHeartbeatFile = $heartbeatFile;
            $worker->process(function () use ($heartbeatFile): array {
                $this->waitForLines($heartbeatFile, 3);

                return ['ok' => true];
            });

            $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1'));

            $lines = file($heartbeatFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $this->assertNotFalse($lines);
            // 1 s handler, 200 ms interval: without this the scheduler sees no
            // heartbeat for the whole job and marks the worker offline after 2 minutes.
            $this->assertGreaterThanOrEqual(3, count($lines));
            $first = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('workers/worker-1/heartbeat', $first['path']);
            $this->assertSame('healthy', $first['body']['status']);
            $this->assertSame(1, $first['body']['currentJobs']);
        } finally {
            @unlink($heartbeatFile);
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_failing_worker_heartbeat_never_disturbs_the_job(): void
    {
        $worker = $this->createWorker(['leaseDuration' => 5, 'heartbeatFraction' => 0.02, 'heartbeatInterval' => 100]);
        $this->assertInstanceOf(TestSpooledWorker::class, $worker);
        $worker->failWorkerHeartbeats = true;
        $worker->process(static function (): array {
            usleep(500_000);

            return ['ok' => true];
        });

        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1'));

        $this->assertSame(1, $worker->getCompletedJobs());
        $this->assertSame(0, $worker->getFailedJobs());
        $this->assertContains('jobs/job-123/complete', array_column($this->posts, 'path'));
    }

    // --- SDKGP-21: stop() drains instead of blocking and dropping the ack ---

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function stop_called_mid_job_lets_the_job_finish_ack_and_deregister_last(): void
    {
        $ref = new stdClass();
        $worker = $this->createWorker(
            ['pollInterval' => 10, 'shutdownTimeout' => 1000],
            $this->lifecycleResponder([[$this->rawJob()]]),
        );
        $ref->worker = $worker;
        $completed = [];
        $stopped = [];
        $sawShutdown = null;
        $worker->on('job:completed', static function (array $event) use (&$completed): void {
            $completed[] = $event['jobId'];
        });
        $worker->on('stopped', static function (array $event) use (&$stopped): void {
            $stopped[] = $event;
        });
        $worker->process(static function (JobContext $ctx) use ($ref, &$sawShutdown): array {
            $ref->worker->stop();
            $sawShutdown = $ctx->isCancelled();
            usleep(300_000);

            return ['done' => true];
        });

        $startedAt = microtime(true);
        $worker->start();

        // The result of the job that was running is acknowledged, then the
        // worker deregisters last; nothing new was claimed after stop().
        $this->assertSame(
            ['workers/register', 'jobs/claim', 'jobs/job-1/complete', 'workers/worker-1/deregister'],
            $this->postedPaths(),
        );
        $complete = array_values(array_filter($this->posts, static fn (array $p): bool => $p['path'] === 'jobs/job-1/complete'))[0];
        $this->assertSame(['done' => true], $complete['body']['result']);
        $this->assertTrue($sawShutdown, 'the handler can see the shutdown and wrap up early');
        $this->assertSame(['job-1'], $completed);
        $this->assertSame(1, $worker->getCompletedJobs());
        $this->assertSame(0, $worker->getFailedJobs());
        $this->assertSame('stopped', $worker->getState());
        $this->assertCount(1, $stopped);
        $this->assertLessThan(20.0, microtime(true) - $startedAt);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_sigterm_handler_that_calls_stop_does_not_block_the_running_job(): void
    {
        $previousHandler = pcntl_signal_get_handler(SIGTERM);
        $previousAsync = pcntl_async_signals(true);
        $ref = new stdClass();

        try {
            $worker = $this->createWorker(
                ['pollInterval' => 10, 'shutdownTimeout' => 3000],
                $this->lifecycleResponder([[$this->rawJob()]]),
            );
            $ref->worker = $worker;
            pcntl_signal(SIGTERM, static function () use ($ref): void {
                $ref->worker->stop();
            });
            $worker->process(static function (): array {
                // SIGTERM lands while this handler is on the stack, exactly as
                // the documented `pcntl_signal(SIGTERM, fn () => $worker->stop())`.
                posix_kill(posix_getpid(), SIGTERM);
                usleep(300_000);

                return ['done' => true];
            });

            $startedAt = microtime(true);
            $worker->start();
            $elapsed = microtime(true) - $startedAt;

            // Before the fix the signal handler blocked for the whole
            // shutdownTimeout and the finished job was never acknowledged.
            $this->assertContains('jobs/job-1/complete', $this->postedPaths());
            $this->assertNotContains('jobs/job-1/fail', $this->postedPaths());
            $this->assertSame('workers/worker-1/deregister', $this->posts[array_key_last($this->posts)]['path']);
            $this->assertLessThan(2.0, $elapsed, 'stop() must not wait out the 3 s shutdownTimeout');
        } finally {
            pcntl_signal(SIGTERM, $previousHandler);
            pcntl_async_signals($previousAsync);
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_handler_that_throws_during_shutdown_is_still_failed(): void
    {
        $ref = new stdClass();
        $worker = $this->createWorker(
            ['pollInterval' => 10, 'shutdownTimeout' => 1000],
            $this->lifecycleResponder([[$this->rawJob()]]),
        );
        $ref->worker = $worker;
        $worker->process(static function () use ($ref): void {
            $ref->worker->stop();

            throw new RuntimeException('upstream exploded');
        });

        $worker->start();

        $fail = array_values(array_filter($this->posts, static fn (array $p): bool => $p['path'] === 'jobs/job-1/fail'))[0];
        $this->assertSame('upstream exploded', $fail['body']['error']);
        $this->assertSame('workers/worker-1/deregister', $this->posts[array_key_last($this->posts)]['path']);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function the_shutdown_timeout_aborts_a_stuck_handler_and_fails_the_job(): void
    {
        $ref = new stdClass();
        $worker = $this->createWorker(
            ['pollInterval' => 10, 'shutdownTimeout' => 1000],
            $this->lifecycleResponder([[$this->rawJob()]]),
        );
        $ref->worker = $worker;
        $worker->process(static function () use ($ref): array {
            $ref->worker->stop();
            sleep(20);

            return ['should-not-complete' => true];
        });

        $startedAt = microtime(true);
        $worker->start();
        $elapsed = microtime(true) - $startedAt;

        $fail = array_values(array_filter($this->posts, static fn (array $p): bool => $p['path'] === 'jobs/job-1/fail'))[0];
        $this->assertSame('Worker shutdown timeout', $fail['body']['error']);
        $this->assertNotContains('jobs/job-1/complete', $this->postedPaths());
        $this->assertSame('workers/worker-1/deregister', $this->posts[array_key_last($this->posts)]['path']);
        $this->assertLessThan(6.0, $elapsed);
        $this->assertGreaterThanOrEqual(0.9, $elapsed);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_stop_requested_during_registration_is_honoured(): void
    {
        $ref = new stdClass();
        $worker = $this->createWorker(
            ['pollInterval' => 10],
            $this->lifecycleResponder([[$this->rawJob()]], onRegister: static function () use ($ref): void {
                $ref->worker->stop();
            }),
        );
        $ref->worker = $worker;
        $worker->process(static fn (): array => ['should-not-run' => true]);

        $worker->start();

        $this->assertSame(['workers/register', 'workers/worker-1/deregister'], $this->postedPaths());
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function jobs_claimed_alongside_the_running_one_are_not_started_after_a_stop(): void
    {
        $ref = new stdClass();
        $worker = $this->createWorker(['leaseDuration' => 30]);
        $ref->worker = $worker;
        $ran = [];
        $worker->process(static function (JobContext $ctx) use ($ref, &$ran): array {
            $ran[] = $ctx->jobId;
            $ref->worker->stop();

            return ['ok' => true];
        });
        $this->markRunning($worker);

        $this->invokePrivate($worker, 'processClaimedJobs', [
            $this->claimedJob('lease-1', 'job-1'),
            $this->claimedJob('lease-2', 'job-2'),
        ]);

        $this->assertSame(['job-1'], $ran);
        $this->assertContains('jobs/job-1/complete', array_column($this->posts, 'path'));
    }

    // --- A stop gives back what has not begun ---

    #[Test]
    #[DataProvider('releaseAnswers')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_job_whose_claim_arrives_after_stop_is_released_and_not_run(?Throwable $refusal): void
    {
        $ref = new stdClass();
        $errors = [];
        $lifecycle = $this->lifecycleResponder(
            [[$this->rawJob()]],
            onClaim: static function () use ($ref): void {
                $ref->worker->stop();
            },
        );
        $worker = $this->createWorker(
            ['pollInterval' => 10],
            static function (string $path, ?array $body) use ($lifecycle, $refusal): array {
                if ($refusal !== null && str_ends_with($path, '/release')) {
                    throw $refusal;
                }

                return $lifecycle($path, $body);
            },
        );
        $ref->worker = $worker;
        $worker->on('worker:error', static function (array $event) use (&$errors): void {
            $errors[] = $event;
        });
        $ran = 0;
        $worker->process(static function () use (&$ran): array {
            $ran++;

            return [];
        });

        $worker->start();

        $this->assertSame(0, $ran);
        $this->assertSame([], $errors);
        $this->assertSame(
            ['workers/register', 'jobs/claim', 'jobs/job-1/release', 'workers/worker-1/deregister'],
            $this->postedPaths(),
        );
        $release = $this->posts[array_search('jobs/job-1/release', array_column($this->posts, 'path'), true)];
        $this->assertSame(['workerId' => 'worker-1', 'leaseId' => 'lease-job-1'], $release['body']);
    }

    /** @return array<string, array{?Throwable}> */
    public static function releaseAnswers(): array
    {
        return [
            'released' => [null],
            'an older server' => [new NotFoundError('Not found')],
            'the lease is lost' => [new ConflictError('Lease expired')],
            'no answer' => [new NetworkError('Connection failed')],
        ];
    }

    #[Test]
    public function every_unbegun_job_of_a_batch_is_released_within_what_the_stop_has_left(): void
    {
        $worker = $this->createWorker(['shutdownTimeout' => 2000]);
        $ran = 0;
        $worker->process(static function () use (&$ran): array {
            $ran++;

            return [];
        });
        $this->markRunning($worker);
        $worker->stop();

        $this->invokePrivate($worker, 'processClaimedJobs', [
            $this->claimedJob('lease-1', 'job-1'),
            $this->claimedJob('lease-2', 'job-2'),
        ]);

        $this->assertSame(0, $ran);
        $this->assertSame(['jobs/job-1/release', 'jobs/job-2/release'], $this->postedPaths());
        $jobs = (new ReflectionClass(SpooledClient::class))->getProperty('jobs');
        $client = (new ReflectionClass(SpooledWorker::class))->getProperty('client')->getValue($worker);
        $http = (new ReflectionClass(BaseResource::class))->getProperty('httpClient')->getValue($jobs->getValue($client));
        $this->assertInstanceOf(CallbackHttpClient::class, $http);
        $this->assertCount(2, $http->limits);
        foreach ($http->limits as $limit) {
            $this->assertGreaterThan(0.0, $limit);
            $this->assertLessThanOrEqual(2.0, $limit);
        }
    }

    // --- Brief 5: job timeout ---

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_handler_past_its_job_timeout_is_aborted_and_the_job_failed(): void
    {
        $timedOut = [];
        $worker = $this->createWorker();
        $worker->on('job:timeout', static function (array $event) use (&$timedOut): void {
            $timedOut[] = $event;
        });
        $worker->process(static function (): array {
            sleep(20);

            return ['should-not-complete' => true];
        });

        $startedAt = microtime(true);
        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1', 'job-123', 1));
        $elapsed = microtime(true) - $startedAt;

        $this->assertLessThan(5.0, $elapsed);
        $this->assertGreaterThanOrEqual(0.9, $elapsed);
        $fail = array_values(array_filter($this->posts, static fn (array $p): bool => $p['path'] === 'jobs/job-123/fail'))[0];
        $this->assertSame('Job timeout exceeded', $fail['body']['error']);
        $this->assertSame('lease-1', $fail['body']['leaseId']);
        $this->assertNotContains('jobs/job-123/complete', array_column($this->posts, 'path'));
        $this->assertCount(1, $timedOut);
        $this->assertSame('job-123', $timedOut[0]['jobId']);
        $this->assertSame(1, $worker->getFailedJobs());
        $this->assertSame(0, pcntl_alarm(0), 'no alarm may outlive the handler');
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_handler_cannot_swallow_the_timeout_with_catch_exception(): void
    {
        $worker = $this->createWorker();
        $worker->process(static function (): array {
            try {
                sleep(20);
            } catch (Exception) {
                return ['swallowed' => true];
            }

            return ['should-not-complete' => true];
        });

        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1', 'job-123', 1));

        $paths = array_column($this->posts, 'path');
        $this->assertContains('jobs/job-123/fail', $paths);
        $this->assertNotContains('jobs/job-123/complete', $paths);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_job_that_finishes_in_time_completes_and_leaves_no_alarm(): void
    {
        $worker = $this->createWorker();
        $worker->process(static function (): array {
            usleep(100_000);

            return ['ok' => true];
        });

        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1', 'job-123', 30));

        $this->assertContains('jobs/job-123/complete', array_column($this->posts, 'path'));
        $this->assertSame(0, pcntl_alarm(0));
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_zero_timeout_means_no_deadline(): void
    {
        $worker = $this->createWorker();
        $alarmDuringHandler = null;
        $worker->process(static function () use (&$alarmDuringHandler): array {
            $alarmDuringHandler = pcntl_alarm(0);

            return ['ok' => true];
        });

        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1', 'job-123', 0));

        $this->assertSame(0, $alarmDuringHandler);
        $this->assertContains('jobs/job-123/complete', array_column($this->posts, 'path'));
    }

    // --- Brief 4 / SDKGP-12: failure text ---

    #[Test]
    public function the_worker_sends_a_default_for_an_empty_error_and_truncates_a_long_one(): void
    {
        $worker = $this->createWorker();
        $events = [];
        $worker->on('job:failed', static function (array $event) use (&$events): void {
            $events[] = $event['error'];
        });

        $this->invokePrivate($worker, 'failJob', $this->claimedJob('lease-1'), '');
        $this->invokePrivate($worker, 'failJob', $this->claimedJob('lease-1'), str_repeat("\u{00e9}", 5000));

        // The event reports what was actually sent.
        $this->assertSame('Job failed', $events[0]);
        $this->assertSame($this->posts[1]['body']['error'], $events[1]);
        $this->assertSame('Job failed', $this->posts[0]['body']['error']);
        $this->assertSame(2048, mb_strlen($this->posts[1]['body']['error'], 'UTF-8'));
        $this->assertSame(1, preg_match('//u', $this->posts[1]['body']['error']));
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_handler_that_throws_with_no_message_still_gets_its_failure_recorded(): void
    {
        $worker = $this->createWorker();
        $worker->process(static function (): void {
            throw new RuntimeException();
        });

        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1'));

        $fail = array_values(array_filter($this->posts, static fn (array $p): bool => $p['path'] === 'jobs/job-123/fail'))[0];
        $this->assertSame('Job failed', $fail['body']['error']);
    }

    // --- Renewal child isolation ---

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function the_renewal_child_runs_in_its_own_process_group(): void
    {
        // A SIGTERM aimed at the worker's whole group must not kill the child
        // that keeps the draining job's lease alive.
        $worker = $this->createWorker();
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($sockets);
        $parentGroup = posix_getpgid(posix_getpid());

        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);
        if ($pid === 0) {
            fclose($sockets[0]);
            $this->invokePrivate($worker, 'configureRenewalChild', posix_getppid());
            fwrite($sockets[1], (string) posix_getpgid(posix_getpid()));
            fclose($sockets[1]);
            while (true) {
                usleep(100_000);
            }
        }

        fclose($sockets[1]);
        $childGroup = (int) stream_get_contents($sockets[0]);
        fclose($sockets[0]);
        posix_kill($pid, SIGKILL);
        pcntl_waitpid($pid, $status);

        $this->assertNotSame($parentGroup, $childGroup);
        $this->assertSame($pid, $childGroup);
    }

    // --- Results ---

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_result_set_on_the_context_is_stored_when_the_handler_returns_nothing(): void
    {
        foreach ([
            [static function (JobContext $ctx): void {
                $ctx->setResult(['r' => 1]);
            }, ['r' => 1]],
            [static function (JobContext $ctx): array {
                $ctx->setResult(['r' => 1]);

                return ['r' => 2];
            }, ['r' => 2]],
        ] as [$handler, $expected]) {
            $worker = $this->createWorker();
            $worker->process($handler);

            $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1'));

            $this->assertSame($expected, $this->posts[0]['body']['result']);
        }
    }

    #[Test]
    public function a_nul_character_does_not_reach_the_api(): void
    {
        $worker = $this->createWorker();
        $anonymous = new class () {
        };

        $this->invokePrivate($worker, 'failJob', $this->claimedJob('l'), 'Unhandled ' . $anonymous::class);
        $this->invokePrivate($worker, 'failJob', $this->claimedJob('l'), "\0");
        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('l'), ["a\0" => ["x\0\0y", 1.0, []], 'text' => '\\u0000', 'o' => new stdClass()]);
        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('l'), ['text' => '\\u0000']);

        $this->assertStringStartsWith('Unhandled class@anonymous/', $this->posts[0]['body']['error']);
        $this->assertSame('Job failed', $this->posts[1]['body']['error']);
        $this->assertSame(
            '{"a":["xy",1.0,[]],"text":"\\\\u0000","o":{}}',
            json_encode($this->posts[2]['body']['result'], JSON_PRESERVE_ZERO_FRACTION),
        );
        $this->assertSame(['text' => '\\u0000'], $this->posts[3]['body']['result']);
    }

    // --- Acknowledging through an outage ---

    /**
     * Drives one job whose acknowledgement gets the given answers in turn; the
     * last one repeats.
     *
     * @param list<Throwable|array<string, mixed>> $answers
     * @param array<string, mixed> $options
     * @param array<string, mixed> $stored The job as the API has it
     * @return array{TestSpooledWorker, list<string>, float} The worker, the events emitted, the seconds waited
     */
    private function settleWith(string $verb, array $answers, array $options = [], array $stored = []): array
    {
        $worker = $this->createWorker($options + ['leaseDuration' => 5], static function (string $path) use (&$answers, $verb, $stored): array {
            if ($path === 'jobs/job-123') {
                return $stored + ['id' => 'job-123', 'status' => 'processing'];
            }
            if ($path !== "jobs/job-123/{$verb}") {
                return ['success' => true];
            }
            $answer = count($answers) > 1 ? array_shift($answers) : $answers[0];

            return $answer instanceof Throwable ? throw $answer : $answer;
        });
        $events = [];
        foreach (['error', 'job:completed', 'job:failed'] as $name) {
            $worker->on($name, static function () use (&$events, $name): void {
                $events[] = $name;
            });
        }

        $worker->clock = 0.0;
        $this->invokePrivate($worker, $verb === 'complete' ? 'completeJob' : 'failJob', $this->claimedJob('lease-1'), 'text');

        return [$worker, $events, $worker->clock];
    }

    #[Test]
    public function an_acknowledgement_is_sent_until_the_api_is_back(): void
    {
        $down = [new NetworkError('refused'), new ServerError('down', 503), new SpooledError('a login page', 200, 'INVALID_RESPONSE'), []];

        [$worker, $events] = $this->settleWith('complete', [...$down, ['success' => true]], ['leaseDuration' => 30]);
        $this->assertSame(['job:completed'], $events);
        $this->assertSame(1, $worker->getCompletedJobs());
        $this->assertCount(5, $this->posts);

        [$worker, $events] = $this->settleWith('fail', [$down[0], ['success' => true]]);
        $this->assertSame(['job:failed'], $events);
        $this->assertSame(1, $worker->getFailedJobs());
    }

    #[Test]
    public function an_acknowledgement_that_is_stored_counts_whatever_the_api_answers_now(): void
    {
        $lost = new NetworkError('connection reset');
        $completed = ['status' => 'completed', 'result' => 'text'];

        [, $events] = $this->settleWith('complete', [$lost, new ConflictError('Job is already completed')], stored: $completed);
        $this->assertSame(['job:completed'], $events);

        // cURL repeats a request itself when a kept-alive connection breaks.
        [, $events] = $this->settleWith('complete', [new ConflictError('Job is already completed')], stored: $completed);
        $this->assertSame(['job:completed'], $events);

        [, $events] = $this->settleWith('fail', [$lost, new NotFoundError('Resource not found')], stored: ['status' => 'scheduled', 'lastError' => 'text', 'retryCount' => 1]);
        $this->assertSame(['job:failed'], $events);

        // A completed job keeps the lease it was completed with.
        [, $events] = $this->settleWith('complete', [new ConflictError('Job is already completed')], stored: ['status' => 'completed', 'result' => null, 'leaseId' => 'lease-1']);
        $this->assertSame(['job:completed'], $events);
    }

    #[Test]
    public function the_same_result_of_another_worker_is_not_this_ones(): void
    {
        [, $events] = $this->settleWith('complete', [new ConflictError('Job is already completed')], stored: ['status' => 'completed', 'result' => 'text', 'leaseId' => 'lease-2']);

        $this->assertSame(['error'], $events);
    }

    #[Test]
    public function a_refusal_is_not_final_while_nobody_can_say_what_is_stored(): void
    {
        $asked = 0;
        $worker = $this->createWorker(['leaseDuration' => 30], static function (string $path) use (&$asked): array {
            return match (true) {
                $path !== 'jobs/job-123' => throw new ConflictError('Job is already completed'),
                ++$asked < 3 => throw new CircuitBreakerOpenError(),
                default => ['id' => 'job-123', 'status' => 'completed', 'result' => 'text', 'leaseId' => 'lease-1'],
            };
        });
        $worker->clock = 0.0;

        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-1'), 'text');

        $this->assertSame(3, $asked);
        $this->assertSame(1, $worker->getCompletedJobs());
    }

    /**
     * One job whose result the API never takes; it would take a failure.
     *
     * @param array<string, mixed> $options
     * @return array{TestSpooledWorker, list<float>} The worker, and when an acknowledgement was sent
     */
    private function settleInVain(Throwable $error, bool $heartbeatsWork, array $options): array
    {
        $attempts = [];
        $worker = $this->createWorker($options, static function (string $path) use (&$attempts, &$worker, $error): array {
            if (str_ends_with($path, '/fail')) {
                return ['success' => true];
            }
            $attempts[] = $worker->clock;

            throw $error;
        });
        $worker->clock = 0.0;
        $worker->failWorkerHeartbeats = !$heartbeatsWork;

        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-1'), 'text');

        return [$worker, $attempts];
    }

    #[Test]
    public function an_outage_is_waited_out_until_the_lease_ends_and_the_worker_keeps_trying_to_report(): void
    {
        [$worker, $attempts] = $this->settleInVain(new NetworkError('refused'), false, ['leaseDuration' => 300]);

        // 1, 2, 4 ... 30 seconds apart, and once more just before the end.
        $this->assertEqualsWithDelta([0.0, 1.0, 3.0, 7.0, 15.0, 31.0, 61.0], array_slice($attempts, 0, 7), 0.01);
        $this->assertEqualsWithDelta(299.5, end($attempts), 0.01);
        $this->assertGreaterThan(20, count($worker->heartbeats));
        foreach ($worker->heartbeats as [$at, $limit]) {
            // Never at the cost of the next attempt.
            $next = min(array_filter($attempts, static fn (float $attempt): bool => $attempt > $at));
            $this->assertLessThanOrEqual($next + 0.01, $at + $limit);
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function the_last_attempt_comes_before_the_end_of_the_lease_not_one_lease_after_the_handler(): void
    {
        $attempts = [];
        // The API is back 0.7 s before the lease ends, and refuses the job after its end.
        $worker = $this->createWorker(['leaseDuration' => 10], static function (string $path) use (&$attempts, &$worker): array {
            if ($path !== 'jobs/job-123/complete') {
                return ['success' => true, 'id' => 'job-123', 'status' => 'pending'];
            }
            $attempts[] = $worker->clock;

            return match (true) {
                $worker->clock < 9.3 => throw new NetworkError('refused'),
                $worker->clock >= 10.0 => throw new ConflictError('Lease expired', 'LEASE_EXPIRED'),
                default => ['success' => true],
            };
        });
        $worker->clock = 0.0;
        $worker->process(static function () use (&$worker): string {
            $worker->clock = 3.0;

            return 'done';
        });

        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1'));

        $this->assertEqualsWithDelta([3.0, 4.0, 6.0, 9.5], $attempts, 0.01);
        $this->assertSame(1, $worker->getCompletedJobs());
    }

    #[Test]
    public function the_client_does_not_retry_an_acknowledgement_that_the_worker_repeats(): void
    {
        $http = static function (TestSpooledWorker $worker): CallbackHttpClient {
            $client = (new ReflectionClass(SpooledWorker::class))->getProperty('client')->getValue($worker);
            $http = (new ReflectionClass(BaseResource::class))->getProperty('httpClient')->getValue($client->jobs);
            self::assertInstanceOf(CallbackHttpClient::class, $http);

            return $http;
        };

        // Its pauses would jump over the end of the lease.
        [$worker] = $this->settleWith('complete', [new NetworkError('refused'), ['success' => true]]);
        $this->assertSame(['jobs/job-123/complete', 'jobs/job-123/complete'], $http($worker)->once);
        [$worker] = $this->settleWith('fail', [new NetworkError('refused'), ['success' => true]]);
        $this->assertSame(['jobs/job-123/fail', 'jobs/job-123/fail'], $http($worker)->once);

        // No time is left after the shutdown timeout: the client's few retries are all there is.
        $worker = $this->createWorker(['shutdownTimeout' => 1000]);
        $worker->clock = 0.0;
        $this->markRunning($worker);
        $worker->stop();
        $worker->clock = 1.0;
        $this->invokePrivate($worker, 'failJob', $this->claimedJob('lease-1'), 'Worker shutdown timeout');
        $this->assertSame(['jobs/job-123/fail'], $this->postedPaths());
        $this->assertSame([], $http($worker)->once);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_renewal_moves_the_end_of_the_lease_that_an_acknowledgement_waits_for(): void
    {
        $renewals = tempnam(sys_get_temp_dir(), 'spooled-heartbeats-');
        $this->assertNotFalse($renewals);

        try {
            $calls = 0;
            $leaseEndsAt = null;
            $worker = $this->createWorker(
                ['leaseDuration' => 5, 'heartbeatFraction' => 0.02],
                static function (string $path) use ($renewals, &$worker, &$leaseEndsAt, &$calls): array {
                    if (str_ends_with($path, '/heartbeat')) {
                        // Three renewals get through, those after them do not.
                        if (count((array) file($renewals)) >= 3) {
                            throw new NetworkError('refused');
                        }
                        file_put_contents($renewals, microtime(true) . "\n", FILE_APPEND);
                    } elseif (str_ends_with($path, '/complete')) {
                        $calls++;
                        $active = (new ReflectionClass(SpooledWorker::class))->getProperty('activeJobs')->getValue($worker);
                        $leaseEndsAt = $active['job-123']->leaseEndsAt;
                    }

                    return ['success' => true];
                },
            );
            $worker->process(function () use ($renewals): string {
                $this->waitForLines($renewals, 3);
                usleep(400_000);

                return 'done';
            });

            $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1'));

            $renewedAt = array_map(floatval(...), (array) file($renewals, FILE_IGNORE_NEW_LINES));
            $this->assertCount(3, $renewedAt);
            $this->assertEqualsWithDelta($renewedAt[2] + 5.0, $leaseEndsAt, 0.1);
            $this->assertSame(1, $calls);
            $this->assertSame(1, $worker->getCompletedJobs());
        } finally {
            @unlink($renewals);
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_lease_is_renewed_in_time_whatever_the_heartbeat_fraction(): void
    {
        $renewals = tempnam(sys_get_temp_dir(), 'spooled-heartbeats-');
        $this->assertNotFalse($renewals);

        try {
            $worker = $this->createWorker(
                ['leaseDuration' => 5, 'heartbeatFraction' => 0.99],
                static function (string $path) use ($renewals): array {
                    if (str_ends_with($path, '/heartbeat')) {
                        file_put_contents($renewals, "renewed\n", FILE_APPEND);
                    }

                    return ['success' => true];
                },
            );
            $worker->process(static function (): string {
                $until = microtime(true) + 5.2;
                while (microtime(true) < $until) {
                    usleep(20_000);
                }

                return 'done';
            });

            $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1'));

            $this->assertSame("renewed\n", file_get_contents($renewals));
            $this->assertSame(1, $worker->getCompletedJobs());
        } finally {
            @unlink($renewals);
        }
    }

    #[Test]
    public function a_worker_that_waits_for_an_acknowledgement_stays_online(): void
    {
        foreach ([new ServerError('busy', 503, retryAfter: 3600.0), new RateLimitError('slow down', retryAfter: 100.0)] as $error) {
            [$worker] = $this->settleInVain($error, true, ['leaseDuration' => 300, 'heartbeatInterval' => 15_000]);

            $previous = 0.0;
            foreach ([...array_column($worker->heartbeats, 0), $worker->clock] as $at) {
                $this->assertLessThanOrEqual($previous + 16.0, $at);
                $previous = $at;
            }
        }
    }

    #[Test]
    public function one_job_that_the_api_cannot_store_does_not_hold_the_worker_for_the_whole_lease(): void
    {
        // Heartbeats are accepted all the time: it is this job, not the API.
        [$worker, $attempts] = $this->settleInVain(new ServerError('An internal error occurred', 500, 'INTERNAL_ERROR'), true, ['leaseDuration' => 3600]);

        $this->assertGreaterThan(60.0, end($attempts));
        $this->assertLessThan(120.0, $worker->clock);
        $this->assertSame(1, $worker->getFailedJobs());

        // A proxy that has a backend only now and then says nothing about the job.
        foreach ([SpooledError::fromResponse(502, '<html>'), SpooledError::fromResponse(404, '404 page not found'), new NetworkError('reset'), new RateLimitError('slow down')] as $outage) {
            [$worker, $attempts] = $this->settleInVain($outage, true, ['leaseDuration' => 300]);

            $this->assertEqualsWithDelta(299.5, end($attempts), 0.01);
            $this->assertSame(0, $worker->getFailedJobs());
        }
    }

    #[Test]
    public function a_result_that_is_refused_fails_the_job_with_the_reason(): void
    {
        foreach ([
            SpooledError::fromResponse(413, '{"code":"PAYLOAD_TOO_LARGE","message":"Payload too large"}'),
            // The limit of a proxy is just as final.
            SpooledError::fromResponse(413, '<html>413 Request Entity Too Large</html>'),
            SpooledError::fromResponse(400, '{"code":"INVALID_JSON","message":"Invalid JSON"}'),
            SpooledError::fromResponse(422, '{"code":"VALIDATION_ERROR","message":"Validation failed"}'),
        ] as $refusal) {
            [$worker, $events] = $this->settleWith('complete', [$refusal]);

            $this->assertSame(['error', 'job:failed'], $events);
            $this->assertSame([0, 1], [$worker->getCompletedJobs(), $worker->getFailedJobs()]);
            $this->assertSame(['jobs/job-123/complete', 'jobs/job-123/fail'], $this->postedPaths());
            $this->assertSame("The server did not accept the job result: {$refusal->getMessage()}", $this->posts[1]['body']['error'] ?? null);
        }
    }

    #[Test]
    public function a_page_of_a_proxy_is_no_refusal_of_the_result(): void
    {
        foreach ([400, 422, 500] as $status) {
            [, $events] = $this->settleWith('complete', [SpooledError::fromResponse($status, '<html>')]);

            $this->assertSame(['error'], $events);
            $this->assertNotContains('jobs/job-123/fail', $this->postedPaths());
        }
    }

    #[Test]
    public function a_stop_request_ends_the_pause_between_two_acknowledgements(): void
    {
        $attempts = [];
        $worker = $this->createWorker(['leaseDuration' => 300, 'shutdownTimeout' => 10_000], static function () use (&$attempts, &$worker): array {
            $attempts[] = $worker->clock;

            return count($attempts) < 8 ? throw new NetworkError('refused') : ['success' => true];
        });
        $worker->clock = 0.0;
        $this->markRunning($worker);
        $worker->onNap = static function () use (&$worker): void {
            if ($worker->clock >= 40.0) {
                $worker->stop();
            }
        };

        $this->invokePrivate($worker, 'completeJob', $this->claimedJob('lease-1'), 'text');

        $this->assertSame(1, $worker->getCompletedJobs());
        $this->assertEqualsWithDelta([31.0, 40.1, 41.1], array_slice($attempts, 5), 0.2);
    }

    #[Test]
    public function a_refusal_alone_is_no_proof_that_an_earlier_attempt_worked(): void
    {
        $leaseGone = new ConflictError('Job lease expired', 'LEASE_EXPIRED');
        foreach ([new RateLimitError('slow down'), new NetworkError('connection refused')] as $first) {
            foreach ([
                // The lease ran out, and another process completed or failed the job.
                ['complete', new ConflictError('Job is already completed'), ['status' => 'completed', 'result' => 'of another process']],
                ['complete', $leaseGone, ['status' => 'pending', 'lastError' => 'Lease expired (worker timeout)', 'retryCount' => 1]],
                ['fail', $leaseGone, ['status' => 'pending', 'lastError' => 'Lease expired (worker timeout)', 'retryCount' => 1]],
                ['fail', new NotFoundError(), ['status' => 'scheduled', 'lastError' => 'text', 'retryCount' => 2]],
            ] as [$verb, $refusal, $stored]) {
                [$worker, $events] = $this->settleWith($verb, [$first, $refusal], stored: $stored);

                $this->assertSame(['error'], $events);
                $this->assertSame([0, 0], [$worker->getCompletedJobs(), $worker->getFailedJobs()]);
            }
        }
    }

    #[Test]
    public function a_long_retry_after_does_not_cost_the_last_attempt_before_the_lease_ends(): void
    {
        [, $events, $elapsed] = $this->settleWith('complete', [new ServerError('busy', 503, retryAfter: 3600.0), ['success' => true]]);

        $this->assertSame(['job:completed'], $events);
        $this->assertEqualsWithDelta(4.5, $elapsed, 0.01);
    }

    #[Test]
    public function an_acknowledgement_is_given_up_when_the_lease_is_over(): void
    {
        [$worker, $events, $elapsed] = $this->settleWith('complete', [new NetworkError('refused')]);

        $this->assertSame(['error'], $events);
        $this->assertSame(0, $worker->getCompletedJobs());
        $this->assertEqualsWithDelta(4.5, $elapsed, 0.01);
    }

    #[Test]
    public function a_refused_acknowledgement_is_not_sent_again(): void
    {
        foreach ([new ConflictError('Job lease expired', 'LEASE_EXPIRED'), new ConflictError('Job is already deadletter'), new NotFoundError()] as $refusal) {
            [, $events] = $this->settleWith('complete', [$refusal]);

            $this->assertSame(['error'], $events);
            $this->assertCount(1, array_keys(array_column($this->posts, 'path'), 'jobs/job-123/complete', true));
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function the_shutdown_timeout_also_bounds_the_acknowledgement(): void
    {
        $worker = $this->createWorker(['leaseDuration' => 30, 'shutdownTimeout' => 2000], static function (string $path): array {
            return str_ends_with($path, '/complete') ? throw new NetworkError('refused') : ['success' => true];
        });
        $worker->process(static function () use ($worker): array {
            $worker->stop();

            return [];
        });
        $this->markRunning($worker);

        $startedAt = microtime(true);
        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1'));

        $this->assertLessThan(20.0, microtime(true) - $startedAt);
        $this->assertGreaterThan(1, count($this->postedPaths()));
    }

    // --- A handler that catches everything ---

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_job_past_its_timeout_is_failed_even_if_the_handler_swallowed_the_abort(): void
    {
        $timedOut = 0;
        $worker = $this->createWorker();
        $worker->on('job:timeout', static function () use (&$timedOut): void {
            $timedOut++;
        });
        $worker->process(static function (): string {
            try {
                sleep(5);
            } catch (Throwable) {
                return 'swallowed';
            }

            return 'finished';
        });

        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1', 'job-123', 1));

        $this->assertSame(['jobs/job-123/fail'], $this->postedPaths());
        $this->assertSame('Job timeout exceeded', $this->posts[array_key_last($this->posts)]['body']['error']);
        $this->assertSame(1, $timedOut);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_handler_that_swallows_aborts_is_aborted_again_and_by_the_shutdown_timeout(): void
    {
        $aborts = [];
        $worker = $this->createWorker(['leaseDuration' => 5, 'shutdownTimeout' => 1000]);
        $worker->process(static function () use (&$aborts, $worker): void {
            $startedAt = microtime(true);
            while (count($aborts) < 3 && microtime(true) - $startedAt < 15) {
                try {
                    usleep(200_000);
                } catch (Throwable $e) {
                    $aborts[] = [$e::class, microtime(true) - $startedAt];
                    $worker->stop();
                }
            }
        });

        $this->markRunning($worker);
        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1', 'job-123', 1));

        $this->assertSame([JobTimeoutError::class, ShutdownTimeoutError::class, JobTimeoutError::class], array_column($aborts, 0));
        $this->assertLessThan(5.0, $aborts[1][1]);
        $this->assertGreaterThan($aborts[0][1] + 4.5, $aborts[2][1]);
        $this->assertSame(['jobs/job-123/fail'], $this->postedPaths());
        $this->assertSame(0, pcntl_alarm(0), 'an alarm was left behind');
    }

    // --- Lease renewal ---

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_foreign_answer_to_a_renewal_does_not_abort_the_handler(): void
    {
        $worker = $this->createWorker(['leaseDuration' => 5, 'heartbeatFraction' => 0.02], static function (string $path): array {
            return str_ends_with($path, '/heartbeat') ? throw new SpooledError('a login page', 200, 'INVALID_RESPONSE') : ['success' => true];
        });
        $worker->process(static function (): array {
            usleep(500_000);

            return [];
        });

        $this->invokePrivate($worker, 'processJob', $this->claimedJob('lease-1'));

        $this->assertSame(['jobs/job-123/complete'], $this->postedPaths());
    }

    #[Test]
    public function a_token_set_later_is_used_for_lease_renewal(): void
    {
        $client = new SpooledClient(new ClientOptions(accessToken: 'old', refreshToken: 'old-refresh', baseUrl: 'http://127.0.0.1:1'));
        $client->setAccessToken('new');
        $client->setRefreshToken('new-refresh');

        $worker = new SpooledWorker($client, ['queueName' => 'q']);
        $options = $this->invokePrivate($worker, 'renewalClientOptions', $client->getOptions(), 5.0);

        $this->assertSame('new', $options->accessToken);
        $this->assertSame('new-refresh', $options->refreshToken);
    }

    // --- Configuration ---

    #[Test]
    public function a_configuration_that_could_never_work_is_refused(): void
    {
        foreach ([['queueName' => ' '], ['concurrency' => 0], ['leaseDuration' => 4], ['leaseDuration' => 3601]] as $bad) {
            try {
                $this->createWorker($bad);
                $this->fail('accepted ' . json_encode($bad));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString((string) array_key_first($bad), $e->getMessage());
            }
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_poll_interval_of_zero_still_pauses(): void
    {
        $claims = 0;
        $ref = new stdClass();
        $worker = $this->createWorker(['pollInterval' => 0], $this->lifecycleResponder([], static function () use (&$claims, $ref): void {
            if (++$claims === 4) {
                $ref->worker->stop();
            }
        }));
        $ref->worker = $worker;
        $worker->process(static fn (): array => []);

        $startedAt = microtime(true);
        $worker->start();

        $this->assertGreaterThan(0.25, microtime(true) - $startedAt);
    }

    /**
     * Claims are answered with the given items in turn: jobs, or an error. The
     * worker stops at the last one.
     *
     * @param list<array<int, array<string, mixed>>|Throwable> $answers
     * @param array<string, mixed> $options
     * @return list<float> Seconds between the claims
     */
    private function pausesBetweenClaims(array $answers, array $options): array
    {
        $times = [];
        $ref = new stdClass();
        $worker = $this->createWorker($options, static function (string $path) use (&$times, $answers, $ref): array {
            if ($path === 'workers/register') {
                return ['id' => 'worker-1'];
            }
            if ($path !== 'jobs/claim') {
                return ['success' => true];
            }
            $times[] = microtime(true);
            $answer = $answers[count($times) - 1];
            if (count($times) === count($answers)) {
                $ref->worker->stop();
            }

            return $answer instanceof Throwable ? throw $answer : ['jobs' => $answer];
        });
        $ref->worker = $worker;
        $worker->process(static fn (): array => []);
        $worker->start();

        $pauses = [];
        for ($i = 1; $i < count($times); $i++) {
            $pauses[] = $times[$i] - $times[$i - 1];
        }

        return $pauses;
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function the_poll_interval_brakes_an_empty_queue_and_not_a_backlog(): void
    {
        [$afterAJob, $afterNothing] = $this->pausesBetweenClaims([[$this->rawJob()], [], []], ['pollInterval' => 1500]);

        $this->assertLessThan(1.0, $afterAJob);
        $this->assertGreaterThanOrEqual(1.45, $afterNothing);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_claim_that_was_rate_limited_is_repeated_only_when_the_server_said_so(): void
    {
        $limited = new RateLimitError('slow down', retryAfter: 1.0);

        [$short] = $this->pausesBetweenClaims([$limited, []], ['pollInterval' => 10]);
        $this->assertGreaterThanOrEqual(0.95, $short);

        // Never less than the interval the user asked for.
        [$long] = $this->pausesBetweenClaims([$limited, []], ['pollInterval' => 1500]);
        $this->assertGreaterThanOrEqual(1.45, $long);
    }
}
