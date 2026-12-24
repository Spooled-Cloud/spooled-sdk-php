<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Realtime;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Spooled\Errors\AuthenticationError;
use Spooled\Errors\AuthorizationError;
use Spooled\Errors\NetworkError;
use Spooled\Errors\NotFoundError;
use Spooled\Errors\RateLimitError;
use Spooled\Errors\ServerError;
use Spooled\Errors\SpooledError;
use Spooled\Realtime\SseClient;
use Throwable;

/**
 * Not in the optional `realtime` group: SseClient only needs Guzzle, a hard
 * dependency, so these run with the default suite.
 */
final class SseClientTest extends TestCase
{
    public function testSseEventParsing(): void
    {
        // Test parsing of SSE event format
        $eventData = "event: job.completed\ndata: {\"jobId\":\"123\"}\n\n";

        // Parse event type
        preg_match('/^event:\s*(.+)$/m', $eventData, $eventMatch);
        $this->assertSame('job.completed', $eventMatch[1] ?? null);

        // Parse data
        preg_match('/^data:\s*(.+)$/m', $eventData, $dataMatch);
        $data = json_decode($dataMatch[1] ?? '{}', true);
        $this->assertSame('123', $data['jobId']);
    }

    public function testSseMultiLineData(): void
    {
        // SSE can have multiple data lines that should be concatenated
        $eventData = "data: line1\ndata: line2\n\n";

        preg_match_all('/^data:\s*(.+)$/m', $eventData, $matches);
        $this->assertCount(2, $matches[1]);
        $this->assertSame('line1', $matches[1][0]);
        $this->assertSame('line2', $matches[1][1]);
    }

    public function testSseEventTypes(): void
    {
        $eventTypes = [
            'job.created',
            'job.completed',
            'job.failed',
            'queue.stats',
            'worker.heartbeat',
        ];

        foreach ($eventTypes as $type) {
            $this->assertMatchesRegularExpression('/^[a-z]+\.[a-z]+$/', $type);
        }
    }

    public function testSseRetryParsing(): void
    {
        $eventData = "retry: 5000\ndata: {}\n\n";

        preg_match('/^retry:\s*(\d+)$/m', $eventData, $retryMatch);
        $this->assertSame('5000', $retryMatch[1] ?? null);
    }

    public function testSseIdParsing(): void
    {
        $eventData = "id: evt_123456\ndata: {}\n\n";

        preg_match('/^id:\s*(.+)$/m', $eventData, $idMatch);
        $this->assertSame('evt_123456', $idMatch[1] ?? null);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parse(SseClient $client, string $frame): ?array
    {
        $method = new ReflectionMethod($client, 'parseEvent');

        /** @var array<string, mixed>|null */
        return $method->invoke($client, $frame);
    }

    public function testParseEventUnwrapsTheApiEnvelope(): void
    {
        $client = new SseClient('https://api.spooled.cloud', 'sp_test_key');
        $frame = "event: job.completed\n"
            . 'data: {"type":"JobCompleted","data":{"job_id":"job_1","queue_name":"orders","duration_ms":12}}'
            . "\n";

        $event = $this->parse($client, $frame);

        $this->assertNotNull($event);
        $this->assertSame('job.completed', $event['type']);
        $this->assertSame('job_1', $event['data']['job_id']);
        $this->assertSame('orders', $event['data']['queue_name']);
        $this->assertSame('JobCompleted', $event['envelope']['type']);
    }

    public function testQueueAndJobSubscriptionsFireForApiEvents(): void
    {
        $client = new SseClient('https://api.spooled.cloud', 'sp_test_key');
        $queueHits = [];
        $jobHits = [];
        $otherHits = [];
        $client->subscribeToQueue('orders', function (array $event) use (&$queueHits): void {
            $queueHits[] = $event;
        });
        $client->subscribeToJob('job_1', function (array $event) use (&$jobHits): void {
            $jobHits[] = $event;
        });
        $client->subscribeToQueue('emails', function (array $event) use (&$otherHits): void {
            $otherHits[] = $event;
        });

        $event = $this->parse(
            $client,
            "event: job.created\n"
            . 'data: {"type":"JobCreated","data":{"job_id":"job_1","queue_name":"orders","priority":0}}'
            . "\n",
        );
        $dispatch = new ReflectionMethod($client, 'dispatchToSubscriptions');
        $dispatch->invoke($client, $event);

        $this->assertCount(1, $queueHits);
        $this->assertCount(1, $jobHits);
        $this->assertCount(0, $otherHits);
        $this->assertSame('job_1', $queueHits[0]['data']['job_id']);
    }

    public function testNonEnvelopeDataIsLeftAlone(): void
    {
        $client = new SseClient('https://api.spooled.cloud', 'sp_test_key');
        $event = $this->parse($client, "event: custom\ndata: {\"jobId\":\"123\"}\n");

        $this->assertNotNull($event);
        $this->assertSame('123', $event['data']['jobId']);
        $this->assertArrayNotHasKey('envelope', $event);
    }

    public function testConnectDeliversEventsLineByLineAndStops(): void
    {
        $body = ": connected\n\n"
            . "event: system.health\n"
            . 'data: {"type":"SystemHealth","data":{"database":true,"redis":true}}' . "\n\n"
            . "event: job.created\n"
            . 'data: {"type":"JobCreated","data":{"job_id":"job_7","queue_name":"orders"}}' . "\n\n"
            . "event: job.completed\n"
            . 'data: {"type":"JobCompleted","data":{"job_id":"job_7","queue_name":"orders"}}' . "\n\n"
            . "event: job.created\n"
            . 'data: {"type":"JobCreated","data":{"job_id":"job_8","queue_name":"orders"}}' . "\n\n";
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], $body)]);
        $client = new SseClient(
            'https://api.spooled.cloud',
            'sp_test_key',
            null,
            null,
            new GuzzleClient(['handler' => HandlerStack::create($mock), 'base_uri' => 'https://api.spooled.cloud']),
        );

        $seen = [];
        $client->subscribeToQueue('orders', function (array $event) use (&$seen, $client): void {
            $seen[] = $event['type'] . ':' . $event['data']['job_id'];
            if (count($seen) === 2) {
                $client->stop();
            }
        });
        (new ReflectionProperty($client, 'running'))->setValue($client, true);
        (new ReflectionMethod($client, 'connect'))->invoke($client);

        // Stops after the second matching event; the third is never dispatched.
        $this->assertSame(['job.created:job_7', 'job.completed:job_7'], $seen);
    }

    // --- SDKGP-22 ---

    public function testTheDefaultTransportDoesNotUseAZeroReadTimeout(): void
    {
        // A zero read timeout makes the stream return immediately when idle, so
        // the read loop spun at 100% CPU between events.
        $client = new SseClient('https://api.spooled.cloud', 'sp_test_key');
        $guzzle = (new ReflectionProperty($client, 'guzzle'))->getValue($client);
        $config = (new ReflectionProperty(GuzzleClient::class, 'config'))->getValue($guzzle);

        $this->assertGreaterThan(0, $config[RequestOptions::READ_TIMEOUT]);
        $this->assertSame(SseClient::READ_TIMEOUT_SECONDS, $config[RequestOptions::READ_TIMEOUT]);
        $this->assertGreaterThan(SseClient::READ_TIMEOUT_SECONDS, SseClient::IDLE_TIMEOUT_SECONDS);
    }

    public function testACleanServerCloseReconnectsWithGrowingBackoff(): void
    {
        // The server closes the stream cleanly (it does so every 30 minutes). The
        // client used to loop straight back into connect() with no delay, and a
        // server that closes right after accepting was retried hot.
        $closed = fn (): Response => new Response(200, ['Content-Type' => 'text/event-stream'], ": connected\n\n");
        $mock = new MockHandler([$closed(), $closed(), $closed(), $closed()]);
        $client = new SseClient(
            'https://api.spooled.cloud',
            'sp_test_key',
            null,
            null,
            new GuzzleClient(['handler' => HandlerStack::create($mock), 'base_uri' => 'https://api.spooled.cloud']),
        );
        (new ReflectionProperty($client, 'reconnectDelay'))->setValue($client, 10);

        $delays = [];
        $client->on('reconnecting', function (array $event) use (&$delays, $client): void {
            $delays[] = $event['delay'];
            if (count($delays) === 3) {
                $client->stop();
            }
        });

        $startedAt = microtime(true);
        $client->listen();

        // Three clean closes -> three backoffs that grow (the attempt counter is
        // not reset by merely connecting), and the fourth response is never used.
        $this->assertSame([10, 20, 40], $delays);
        $this->assertSame(1, $mock->count());
        $this->assertGreaterThanOrEqual(0.03, microtime(true) - $startedAt);
    }

    public function testStopEndsTheBackoffSleepWithoutWaitingItOut(): void
    {
        $mock = new MockHandler([new Response(200, [], ''), new Response(200, [], '')]);
        $client = new SseClient(
            'https://api.spooled.cloud',
            'sp_test_key',
            null,
            null,
            new GuzzleClient(['handler' => HandlerStack::create($mock), 'base_uri' => 'https://api.spooled.cloud']),
        );
        (new ReflectionProperty($client, 'reconnectDelay'))->setValue($client, 20_000);
        $client->on('reconnecting', function () use ($client): void {
            $client->stop();
        });

        $startedAt = microtime(true);
        $client->listen();

        $this->assertLessThan(15.0, microtime(true) - $startedAt);
    }

    // --- A stream that goes quiet, breaks off or is refused ---

    /** A stream in memory that times out where `$reads` holds null, as Guzzle does on a socket. */
    private function quietStream(array $reads): StreamInterface
    {
        $timedOut = false;

        return FnStream::decorate(Utils::streamFor(''), [
            'eof' => static function () use (&$reads): bool {
                return $reads === [];
            },
            'read' => static function () use (&$reads, &$timedOut): string {
                $timedOut = false;
                if ($reads === []) {
                    return '';
                }
                $byte = array_shift($reads);
                $timedOut = $byte === null;

                return $byte ?? throw new RuntimeException('Unable to read from stream');
            },
            'getMetadata' => static function (?string $key = null) use (&$timedOut): mixed {
                return $key === 'timed_out' ? $timedOut : [];
            },
        ]);
    }

    /**
     * @param array<Response|Throwable> $answers
     * @param array<int, array{request: \Psr\Http\Message\RequestInterface}> $history
     */
    private function sseClient(array $answers, array &$history = [], ?callable $tokenProvider = null): SseClient
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($history));
        $client = new SseClient(
            'https://api.test/prefix',
            'sp_test_key',
            httpClient: new GuzzleClient(['handler' => $stack, 'base_uri' => 'https://api.test/prefix/']),
            tokenProvider: $tokenProvider,
        );
        (new ReflectionProperty($client, 'reconnectDelay'))->setValue($client, 1);

        return $client;
    }

    public function testAQuietStreamStaysConnected(): void
    {
        $event = str_split("event: job.created\ndata: {\"type\":\"JobCreated\",\"data\":{\"job_id\":\"j1\",\"queue_name\":\"q\"}}\n\n");
        // Silence before, in the middle of a line, and after.
        $reads = [null, null, ...array_slice($event, 0, 30), null, ...array_slice($event, 30), null];
        $history = [];
        $client = $this->sseClient([new Response(200, [], $this->quietStream($reads)), new Response(503)], $history);
        $seen = [];
        $connections = 0;
        $client->on('connected', static function () use (&$connections): void {
            $connections++;
        });
        $client->on('reconnecting', static fn () => $client->stop());
        $client->subscribeToQueue('q', static function (array $event) use (&$seen): void {
            $seen[] = $event['data']['job_id'];
        });

        $client->listen();

        $this->assertSame(['j1'], $seen);
        $this->assertSame(1, $connections);
        $this->assertCount(1, $history);
    }

    public function testARefusedStreamEndsWithTheError(): void
    {
        foreach ([[401, AuthenticationError::class], [403, AuthorizationError::class], [404, NotFoundError::class], [301, SpooledError::class]] as [$status, $class]) {
            $history = [];
            $refusal = static fn (): Response => new Response($status, ['Location' => 'https://other.test/'], '{"message":"no","code":"X"}');
            $client = $this->sseClient([$refusal(), $refusal()], $history);

            try {
                $client->subscribeToQueue('q', static fn () => null)->listen();
                $this->fail("HTTP {$status} did not end the stream");
            } catch (SpooledError $e) {
                $this->assertInstanceOf($class, $e);
                $this->assertSame($status, $e->statusCode);
            }
            $this->assertCount(1, $history);

            // With an error handler it is told, and listen() returns.
            $told = null;
            $client = $this->sseClient([$refusal(), $refusal()]);
            $client->on('error', static function (array $event) use (&$told): void {
                $told = $event['error'];
            });
            $client->listen();
            $this->assertInstanceOf($class, $told);
        }
    }

    public function testAnOutageDoesNotEndTheStreamEvenAtTheStart(): void
    {
        $errors = [];
        $delays = [];
        $client = $this->sseClient([
            new ConnectException('refused', new Request('GET', 'https://api.test')),
            new Response(503, ['Retry-After' => '1']),
            new Response(429),
            new Response(200, [], "event: job.failed\ndata: {\"type\":\"JobFailed\",\"data\":{\"job_id\":\"j\"}}\n\n"),
        ]);
        $client->on('error', static function (array $event) use (&$errors): void {
            $errors[] = $event['error']::class;
        });
        $client->on('reconnecting', static function (array $event) use (&$delays): void {
            $delays[] = $event['delay'];
        });
        $client->on('job.failed', static fn () => $client->stop());

        $client->listen();

        $this->assertSame([NetworkError::class, ServerError::class, RateLimitError::class], $errors);
        $this->assertSame([1, 1000, 4], $delays);
    }

    public function testAProxyThatAnswersForTheApiDoesNotEndTheStream(): void
    {
        $event = "event: job.failed\ndata: {\"type\":\"JobFailed\",\"data\":{\"job_id\":\"j\"}}\n\n";
        $history = [];
        $errors = [];
        $seen = 0;
        $client = $this->sseClient([
            new Response(404, [], "404 page not found\n"),
            new Response(200, [], $event),
            new Response(404, [], "404 page not found\n"),
            new Response(401, [], '<html>proxy</html>'),
            new Response(302, ['Location' => '/maintenance']),
            new Response(200, [], $event),
        ], $history);
        $client->on('error', static function (array $event) use (&$errors): void {
            $errors[] = $event['error']->statusCode;
        });
        $client->on('job.failed', static function () use (&$seen, $client): void {
            if (++$seen === 2) {
                $client->stop();
            }
        });

        $client->listen();

        $this->assertSame(2, $seen);
        $this->assertSame([404, 404, 401, 302], $errors);
        $this->assertCount(6, $history);
    }

    public function testTheApisOwnRefusalEndsAStreamThatHasBeenOpen(): void
    {
        foreach ([[404, 'NOT_FOUND', NotFoundError::class], [401, 'UNAUTHORIZED', AuthenticationError::class]] as [$status, $code, $class]) {
            $client = $this->sseClient([new Response(200), new Response($status, [], json_encode(['code' => $code, 'message' => 'from the API']))]);

            try {
                $client->subscribe(static fn () => null)->listen();
                $this->fail("HTTP {$status} did not end the stream");
            } catch (SpooledError $e) {
                $this->assertInstanceOf($class, $e);
                $this->assertSame('from the API', $e->getMessage());
            }
        }
    }

    public function testARefusedTokenIsReplacedWhenThereIsANewOne(): void
    {
        $history = [];
        $tokens = ['old', 'new', 'new', 'new'];
        $refused = new Response(401, ['X-Api-Version' => '1']);
        $client = $this->sseClient([$refused, $refused], $history, static function () use (&$tokens): string {
            return array_shift($tokens) ?? 'new';
        });

        try {
            $client->listen();
            $this->fail('the second refusal did not end the stream');
        } catch (AuthenticationError) {
        }

        $this->assertSame(['Bearer old', 'Bearer new'], array_map(
            static fn (array $entry): string => $entry['request']->getHeaderLine('Authorization'),
            $history,
        ));
    }

    public function testASingleSubscriptionIsFilteredByTheServer(): void
    {
        $noop = static fn () => null;
        foreach ([
            'queue=my%20queue' => static fn (SseClient $c) => $c->subscribeToQueue('my queue', $noop),
            'job_id=j%3A1' => static fn (SseClient $c) => $c->subscribeToJob('j:1', $noop),
            '' => static fn (SseClient $c) => $c->subscribeToQueue('a', $noop)->subscribeToQueue('b', $noop),
        ] as $query => $subscribe) {
            $history = [];
            $client = $this->sseClient([new Response(200)], $history);
            $subscribe($client);
            $client->on('reconnecting', static fn () => $client->stop())->listen();

            $this->assertSame('/prefix/api/v1/events', $history[0]['request']->getUri()->getPath());
            $this->assertSame($query, $history[0]['request']->getUri()->getQuery());
        }

        // A handler for an event type wants the events of every queue.
        $history = [];
        $client = $this->sseClient([new Response(200)], $history);
        $client->subscribeToQueue('a', $noop)->on('job.created', $noop)->on('reconnecting', static fn () => $client->stop());
        $client->listen();
        $this->assertSame('', $history[0]['request']->getUri()->getQuery());
    }

    public function testAStatusChangeIsFoundUnderItsWebSocketName(): void
    {
        $client = $this->sseClient([new Response(200, [], "event: job.status\ndata: {\"type\":\"JobStatusChange\",\"data\":{\"job_id\":\"j\"}}\n\n")]);
        $seen = [];
        $client->on('job.status_changed', static function (array $event) use (&$seen, $client): void {
            $seen[] = $event['data']['job_id'];
            $client->stop();
        });

        $client->listen();

        $this->assertSame(['j'], $seen);
    }
}
