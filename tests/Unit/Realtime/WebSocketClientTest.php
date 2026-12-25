<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Realtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Spooled\Errors\AuthenticationError;
use Spooled\Errors\NetworkError;
use Spooled\Errors\ServerError;
use Spooled\Realtime\SpooledRealtime;
use Spooled\Realtime\SseClient;
use Spooled\Realtime\WebSocketClient;

/**
 * Offline unit tests for the WebSocket client's event mapping and the
 * client-command wire format. These use reflection to exercise message
 * handling and command sending without opening a real connection, so they
 * run in the default suite (no network group).
 */
final class WebSocketClientTest extends TestCase
{
    #[Test]
    public function it_dispatches_pascal_case_job_completed_to_dotted_handler(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'jwt-token',
        );

        $received = null;
        $client->on('job.completed', function (array $event) use (&$received): void {
            $received = $event;
        });

        // The backend serializes a completed job as {"type":"JobCompleted",...}.
        $this->invokeHandleMessage($client, (string) json_encode([
            'type' => 'JobCompleted',
            'data' => [
                'job_id' => 'job_abc',
                'queue_name' => 'emails',
                'duration_ms' => 12,
            ],
        ]));

        $this->assertNotNull($received, 'job.completed handler should fire for a JobCompleted event');
        $this->assertSame('JobCompleted', $received['type']);
        $this->assertSame('job_abc', $received['data']['job_id']);
    }

    #[Test]
    public function it_does_not_dispatch_to_a_mismatched_handler_but_does_dispatch_to_catch_all(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'jwt-token',
        );

        $wrongFired = false;
        $catchAllFired = false;

        $client->on('job.created', function (array $event) use (&$wrongFired): void {
            $wrongFired = true;
        });
        $client->on('message', function (array $event) use (&$catchAllFired): void {
            $catchAllFired = true;
        });

        $this->invokeHandleMessage($client, (string) json_encode([
            'type' => 'JobCompleted',
            'data' => ['job_id' => 'job_abc'],
        ]));

        $this->assertFalse($wrongFired, 'job.created handler must not fire for a JobCompleted event');
        $this->assertTrue($catchAllFired, 'the catch-all message handler must still fire');
    }

    #[Test]
    #[DataProvider('eventTypeMappingProvider')]
    public function it_maps_every_backend_variant_to_its_dotted_name(string $pascalCase, string $dotted): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'jwt-token',
        );

        $fired = false;
        $client->on($dotted, function (array $event) use (&$fired): void {
            $fired = true;
        });

        $this->invokeHandleMessage($client, (string) json_encode([
            'type' => $pascalCase,
            'data' => [],
        ]));

        $this->assertTrue($fired, "{$pascalCase} should dispatch to the {$dotted} handler");
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function eventTypeMappingProvider(): array
    {
        return [
            'JobStatusChange' => ['JobStatusChange', 'job.status_changed'],
            'JobCreated' => ['JobCreated', 'job.created'],
            'JobCompleted' => ['JobCompleted', 'job.completed'],
            'JobFailed' => ['JobFailed', 'job.failed'],
            'QueueStats' => ['QueueStats', 'queue.stats'],
            'WorkerHeartbeat' => ['WorkerHeartbeat', 'worker.heartbeat'],
            'WorkerRegistered' => ['WorkerRegistered', 'worker.registered'],
            'WorkerDeregistered' => ['WorkerDeregistered', 'worker.deregistered'],
            'SystemHealth' => ['SystemHealth', 'system.health'],
            'Ping' => ['Ping', 'ping'],
            'Error' => ['Error', 'error'],
        ];
    }

    #[Test]
    public function subscribe_to_queue_sends_backend_client_command(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'jwt-token',
        );

        $fake = $this->attachFakeConnection($client);

        $client->subscribeToQueue('emails');

        $this->assertCount(1, $fake->sent);
        $payload = json_decode($fake->sent[0], true);

        $this->assertSame('subscribe', $payload['cmd']);
        $this->assertSame('emails', $payload['queue']);
        $this->assertNull($payload['job_id']);
    }

    #[Test]
    public function subscribe_to_job_sends_backend_client_command(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'jwt-token',
        );

        $fake = $this->attachFakeConnection($client);

        $client->subscribeToJob('job_abc');

        $this->assertCount(1, $fake->sent);
        $payload = json_decode($fake->sent[0], true);

        $this->assertSame('subscribe', $payload['cmd']);
        $this->assertNull($payload['queue']);
        $this->assertSame('job_abc', $payload['job_id']);
    }

    #[Test]
    public function unsubscribe_sends_backend_client_command(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'jwt-token',
        );

        $fake = $this->attachFakeConnection($client);

        $client->unsubscribe(queue: 'emails');

        $this->assertCount(1, $fake->sent);
        $payload = json_decode($fake->sent[0], true);

        $this->assertSame('unsubscribe', $payload['cmd']);
        $this->assertSame('emails', $payload['queue']);
        $this->assertNull($payload['job_id']);
    }

    private function invokeHandleMessage(WebSocketClient $client, string $message): void
    {
        $method = new ReflectionMethod($client, 'handleMessage');
        $method->invoke($client, $message);
    }

    /**
     * Attach a fake connection that captures sent frames, so subscribe/
     * unsubscribe emit their commands immediately (as they do when already
     * connected).
     */
    private function attachFakeConnection(WebSocketClient $client): object
    {
        $fake = new class () {
            /** @var list<string> */
            public array $sent = [];

            public bool $closed = false;

            public function send(string $data): void
            {
                $this->sent[] = $data;
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };

        $property = new ReflectionProperty($client, 'connection');
        $property->setValue($client, $fake);

        return $fake;
    }

    #[Test]
    public function a_server_that_accepts_and_closes_is_tried_again_with_a_growing_delay(): void
    {
        // Opening used to reset the delay, so a server that accepts and then
        // closes (close 1011, event channel closed) was dialed hot.
        $client = $this->client();

        for ($attempt = 1; $attempt <= 50; $attempt++) {
            $this->invoke($client, 'noteConnected');
            $this->assertNull($this->invoke($client, 'noteDisconnect', 1011));
            $this->assertSame($attempt, $this->propertyValue($client, 'reconnectAttempts'));
        }
    }

    #[Test]
    public function a_connection_that_stayed_up_resets_the_reconnect_counter(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'jwt-token',
        );
        $this->setProperty($client, 'reconnectAttempts', 7);
        $this->setProperty($client, 'connectedAt', microtime(true) - 31);

        $this->assertNull($this->invoke($client, 'noteDisconnect', 1011));
        $this->assertSame(1, $this->propertyValue($client, 'reconnectAttempts'));
    }

    #[Test]
    public function close_1008_does_not_reuse_the_rejected_access_token(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'dead-jwt',
        );
        $this->setProperty($client, 'presentedToken', 'dead-jwt');
        $this->setProperty($client, 'running', true);

        $error = null;
        $client->on('error', static function (array $event) use (&$error): void {
            $error = $event['error'];
        });

        $this->invoke($client, 'scheduleReconnect', 1008);

        $this->assertFalse($this->propertyValue($client, 'running'));
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertStringContainsString('1008', $error->getMessage());
        $this->assertSame('wss://api.spooled.cloud/api/v1/ws', $this->invoke($client, 'buildUrl'));
        $this->assertStringNotContainsString('dead-jwt', (string) $this->invoke($client, 'buildUrl'));
    }

    #[Test]
    public function close_1008_reconnects_when_the_provider_returns_a_different_token(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'dead-jwt',
            tokenProvider: static fn (): string => 'fresh-jwt',
        );
        $this->setProperty($client, 'presentedToken', 'dead-jwt');

        $this->assertNull($this->invoke($client, 'noteDisconnect', 1008));
        $this->assertSame(
            'wss://api.spooled.cloud/api/v1/ws?token=fresh-jwt',
            $this->invoke($client, 'buildUrl'),
        );
    }

    #[Test]
    public function close_1008_does_not_dial_when_the_provider_repeats_the_rejected_token(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'also-dead',
            tokenProvider: static fn (): string => 'dead-jwt',
        );
        $this->setProperty($client, 'presentedToken', 'dead-jwt');
        $this->setProperty($client, 'running', true);
        $this->invoke($client, 'noteDisconnect', 1008);

        $error = null;
        $client->on('error', static function (array $event) use (&$error): void {
            $error = $event['error'];
        });

        // No socket: the only token left is the one close 1008 rejected.
        $this->invoke($client, 'openConnection');

        $this->assertFalse($this->propertyValue($client, 'running'));
        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertStringContainsString('1008', $error->getMessage());
        $this->assertNull($this->propertyValue($client, 'presentedToken'));
    }

    #[Test]
    public function close_1008_forces_a_refresh_and_dials_the_new_token(): void
    {
        // A provider that still holds the rejected JWT must be asked to mint
        // another. Stopping on the repeated string is what stranded a client
        // whose API-key JWT was cached for the rest of its lifetime.
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            tokenProvider: static function (bool $forceRefresh = false): string {
                return $forceRefresh ? 'fresh-jwt' : 'dead-jwt';
            },
        );
        $this->setProperty($client, 'presentedToken', 'dead-jwt');
        $this->setProperty($client, 'running', true);

        $this->assertNull($this->invoke($client, 'noteDisconnect', 1008));
        $this->assertSame(
            'wss://api.spooled.cloud/api/v1/ws?token=fresh-jwt',
            $this->invoke($client, 'buildUrl'),
        );
        $this->assertTrue($this->propertyValue($client, 'running'));
    }

    #[Test]
    public function close_1008_stops_when_the_fresh_token_is_rejected_too(): void
    {
        $refreshes = 0;
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            tokenProvider: static function (bool $forceRefresh = false) use (&$refreshes): string {
                if ($forceRefresh) {
                    $refreshes++;

                    return 'fresh-jwt';
                }

                return 'dead-jwt';
            },
        );
        $this->setProperty($client, 'presentedToken', 'dead-jwt');

        $this->assertNull($this->invoke($client, 'noteDisconnect', 1008));
        $this->assertSame(
            'wss://api.spooled.cloud/api/v1/ws?token=fresh-jwt',
            $this->invoke($client, 'buildUrl'),
        );
        $this->assertSame(1, $refreshes);

        // The replacement was rejected before the socket stayed up.
        $stop = $this->invoke($client, 'noteDisconnect', 1008);
        $this->assertIsString($stop);
        $this->assertStringContainsString('1008', $stop);

        // Neither rejected token is presented, and there is no third login.
        $this->assertSame(
            'wss://api.spooled.cloud/api/v1/ws',
            $this->invoke($client, 'buildUrl'),
        );
        $this->assertSame(1, $refreshes);
    }

    #[Test]
    public function close_1008_after_a_stable_connection_refreshes_again(): void
    {
        $issued = 0;
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            tokenProvider: static function (bool $forceRefresh = false) use (&$issued): string {
                if ($forceRefresh) {
                    $issued++;
                }

                return 'jwt-' . $issued;
            },
        );

        $this->assertSame(
            'wss://api.spooled.cloud/api/v1/ws?token=jwt-0',
            $this->invoke($client, 'buildUrl'),
        );
        $this->invoke($client, 'noteConnected');
        $this->assertNull($this->invoke($client, 'noteDisconnect', 1008));
        $this->assertSame(
            'wss://api.spooled.cloud/api/v1/ws?token=jwt-1',
            $this->invoke($client, 'buildUrl'),
        );

        // The replacement stayed up, so a later revocation may refresh again.
        $this->invoke($client, 'noteConnected');
        $this->setProperty($client, 'connectedAt', microtime(true) - 31);
        $this->assertNull($this->invoke($client, 'noteDisconnect', 1008));
        $this->assertSame(
            'wss://api.spooled.cloud/api/v1/ws?token=jwt-2',
            $this->invoke($client, 'buildUrl'),
        );
    }

    #[Test]
    public function disconnect_after_a_stable_connection_resets_reconnect_attempts(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'jwt-token',
        );
        $this->setProperty($client, 'reconnectAttempts', 7);
        $this->setProperty($client, 'connectedAt', microtime(true) - 31);
        $this->setProperty($client, 'running', true);

        $client->disconnect();

        $this->assertSame(0, $this->propertyValue($client, 'reconnectAttempts'));
        $this->assertFalse($this->propertyValue($client, 'running'));
        $this->assertNull($this->propertyValue($client, 'connectedAt'));
    }

    #[Test]
    public function disconnect_before_the_connection_is_stable_keeps_reconnect_attempts(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.spooled.cloud',
            accessToken: 'jwt-token',
        );
        $this->setProperty($client, 'reconnectAttempts', 7);
        $this->setProperty($client, 'connectedAt', microtime(true));
        $this->setProperty($client, 'running', true);

        $client->disconnect();

        $this->assertSame(7, $this->propertyValue($client, 'reconnectAttempts'));
        $this->assertFalse($this->propertyValue($client, 'running'));
    }

    private function invoke(WebSocketClient $client, string $method, mixed ...$args): mixed
    {
        $reflection = new ReflectionMethod($client, $method);

        return $reflection->invoke($client, ...$args);
    }

    private function setProperty(WebSocketClient $client, string $name, mixed $value): void
    {
        $property = new ReflectionProperty($client, $name);
        $property->setValue($client, $value);
    }

    private function propertyValue(WebSocketClient $client, string $name): mixed
    {
        $property = new ReflectionProperty($client, $name);

        return $property->getValue($client);
    }

    // --- Subscriptions ---

    #[Test]
    public function events_outside_the_subscriptions_are_dropped(): void
    {
        $client = $this->client();
        $seen = [];
        $client->on('message', static function (array $event) use (&$seen): void {
            $seen[] = ($event['data']['queue_name'] ?? $event['type']) . '/' . ($event['data']['job_id'] ?? '');
        });
        $deliver = function () use ($client, &$seen): array {
            $seen = [];
            foreach ([['a', '1'], ['a', '2'], ['b', '3']] as [$queue, $job]) {
                $this->invokeHandleMessage($client, (string) json_encode(['type' => 'JobCreated', 'data' => ['queue_name' => $queue, 'job_id' => $job]]));
            }
            $this->invokeHandleMessage($client, '{"type":"WorkerHeartbeat","data":{"worker_id":"w"}}');
            $this->invokeHandleMessage($client, '{"type":"Ping","data":{}}');

            return $seen;
        };

        $this->assertSame(['a/1', 'a/2', 'b/3', 'WorkerHeartbeat/', 'Ping/'], $deliver());

        // The server sends everything until it has read the subscribe command.
        $client->subscribeToQueue('b')->subscribe(queue: 'a', jobId: '2');
        $this->assertSame(['a/2', 'b/3', 'Ping/'], $deliver());

        $client->subscribeToJob('1');
        $this->assertSame(['a/1', 'a/2', 'b/3', 'Ping/'], $deliver());

        // As on the server, a queue takes the filters for its jobs along.
        $client->unsubscribe(queue: 'a');
        $this->assertSame(['a/1', 'b/3', 'Ping/'], $deliver());

        // And again everything once the last filter is gone.
        $client->unsubscribe(jobId: '1')->unsubscribe(queue: 'b');
        $this->assertSame(['Ping/'], $deliver());
    }

    #[Test]
    public function a_single_subscription_is_part_of_the_address(): void
    {
        $this->assertSame('wss://api.test/api/v1/ws?token=jwt&queue=my+queue', $this->invoke($this->client()->subscribeToQueue('my queue'), 'buildUrl'));
        $this->assertSame('wss://api.test/api/v1/ws?token=jwt&job_id=j1', $this->invoke($this->client()->subscribeToJob('j1'), 'buildUrl'));
        $this->assertSame('wss://api.test/api/v1/ws?token=jwt', $this->invoke($this->client()->subscribeToJob('j1')->subscribeToQueue('q'), 'buildUrl'));
        $this->assertSame('wss://api.test/api/v1/ws?token=jwt', $this->invoke($this->client()->subscribe(), 'buildUrl'));
        foreach (['wss://api.test/', 'wss://api.test/api', 'wss://api.test/api/v1/'] as $wsUrl) {
            $this->assertSame('wss://api.test/api/v1/ws?token=jwt', $this->invoke(new WebSocketClient(wsUrl: $wsUrl, accessToken: 'jwt'), 'buildUrl'));
        }
    }

    // --- The life of a connection ---

    #[Test]
    public function a_silent_connection_is_replaced(): void
    {
        $client = $this->client();
        $events = [];
        foreach (['disconnected', 'reconnecting'] as $name) {
            $client->on($name, static function () use (&$events, $name): void {
                $events[] = $name;
            });
        }
        $fake = $this->attachFakeConnection($client);
        $this->setProperty($client, 'running', true);
        $this->invoke($client, 'noteConnected');

        $this->invoke($client, 'checkLiveness');
        $this->assertSame([], $events);

        $this->setProperty($client, 'lastMessageAt', microtime(true) - 91);
        $this->invokeHandleMessage($client, '{"type":"Ping","data":{}}');
        $this->invoke($client, 'checkLiveness');
        $this->assertSame([], $events, 'a ping is a sign of life');

        $this->setProperty($client, 'lastMessageAt', microtime(true) - 91);
        $this->invoke($client, 'checkLiveness');
        $this->assertSame(['disconnected', 'reconnecting'], $events);
        $this->assertTrue($fake->closed);

        // The planned reconnect does not outlive disconnect().
        $this->assertArrayHasKey('reconnect', $this->propertyValue($client, 'timers'));
        $client->disconnect();
        $this->assertSame([], $this->propertyValue($client, 'timers'));
    }

    #[Test]
    #[DataProvider('handlersOfAnEvent')]
    public function the_time_a_handler_takes_is_no_silence(string $handler): void
    {
        $client = $this->client();
        $client->on($handler, function () use ($client): void {
            // Stands for a handler that works for 91 seconds.
            $this->setProperty($client, 'lastMessageAt', microtime(true) - 91);

            throw new RuntimeException('A handler that fails took its time too');
        });
        $this->attachFakeConnection($client);
        $this->setProperty($client, 'running', true);
        $this->invoke($client, 'noteConnected');

        $this->invokeHandleMessage($client, '{"type":"JobCreated","data":{"job_id":"j"}}');
        $this->invoke($client, 'checkLiveness');
        $ended = $this->propertyValue($client, 'connection') === null;
        $client->disconnect();

        $this->assertFalse($ended);
    }

    /** @return iterable<string, array{string}> */
    public static function handlersOfAnEvent(): iterable
    {
        yield 'of its type' => ['job.created'];
        yield 'of all messages' => ['message'];
    }

    #[Test]
    public function disconnect_in_the_reconnecting_handler_plans_no_reconnect(): void
    {
        $client = $this->client();
        $client->on('reconnecting', static fn () => $client->disconnect());
        $this->setProperty($client, 'running', true);

        $this->invoke($client, 'connectionRefused', new RuntimeException('Connection refused'));
        $left = array_keys($this->propertyValue($client, 'timers'));
        $client->disconnect();

        $this->assertSame([], $left);
    }

    #[Test]
    public function a_refusal_that_cannot_change_stops_the_client_and_an_outage_does_not(): void
    {
        foreach ([403 => true, 404 => true, 301 => true, 401 => true, 429 => false, 408 => false, 503 => false] as $status => $stops) {
            $client = $this->client();
            $this->setProperty($client, 'running', true);
            $this->invoke($client, 'buildUrl');

            $this->invoke($client, 'connectionRefused', self::refusal($status));

            $this->assertSame(!$stops, $this->propertyValue($client, 'running'), "HTTP {$status}");
            $this->assertSame($stops, $this->propertyValue($client, 'stopError') !== null);
            $client->disconnect();
        }
    }

    /** What the connector reports: the head of the answer, and the body as far as it came with it. */
    private static function refusal(int $status, string $headers = "X-Api-Version: 1\r\n", string $body = ''): RuntimeException
    {
        return new RuntimeException("HTTP/1.1 {$status} Some Reason\r\n{$headers}\r\n{$body}");
    }

    #[Test]
    public function a_proxy_that_answers_for_the_api_does_not_stop_the_client(): void
    {
        foreach ([401, 403, 404, 502] as $status) {
            $client = $this->client();
            $this->setProperty($client, 'running', true);
            $this->invoke($client, 'buildUrl');

            $this->invoke($client, 'connectionRefused', self::refusal($status, "Content-Type: text/plain\r\n", '404 page not found'));

            $this->assertTrue($this->propertyValue($client, 'running'), "HTTP {$status}");
            // A proxy knows nothing about the token.
            $this->assertSame([], $this->propertyValue($client, 'rejectedTokens'));
            $client->disconnect();
        }
    }

    #[Test]
    public function a_redirect_stops_the_client_only_while_it_never_was_connected(): void
    {
        foreach ([false, true] as $wasConnected) {
            $client = $this->client();
            $this->setProperty($client, 'running', true);
            if ($wasConnected) {
                $this->invoke($client, 'noteConnected');
            }

            $this->invoke($client, 'connectionRefused', self::refusal(302, "Location: /maintenance\r\n"));

            $this->assertSame($wasConnected, $this->propertyValue($client, 'running'));
            $client->disconnect();
        }
    }

    #[Test]
    public function a_refusal_says_what_the_api_said(): void
    {
        $client = $this->client();
        $this->setProperty($client, 'running', true);

        $this->invoke($client, 'connectionRefused', self::refusal(403, body: '{"code":"ACCESS_DENIED","message":"The key may not see this queue"}'));

        $error = $this->propertyValue($client, 'stopError');
        $this->assertSame(403, $error->getCode());
        $this->assertStringContainsString('The key may not see this queue', $error->getMessage());
    }

    #[Test]
    public function a_token_refused_at_the_door_is_replaced_once(): void
    {
        $client = new WebSocketClient(
            wsUrl: 'wss://api.test',
            tokenProvider: static fn (bool $forceRefresh = false): string => $forceRefresh ? 'fresh' : 'stale',
        );
        $this->setProperty($client, 'running', true);
        $this->invoke($client, 'buildUrl');

        $this->invoke($client, 'connectionRefused', self::refusal(401));
        $this->assertSame('wss://api.test/api/v1/ws?token=fresh', $this->invoke($client, 'buildUrl'));

        $this->invoke($client, 'connectionRefused', self::refusal(401));
        $this->assertFalse($this->propertyValue($client, 'running'));
        $client->disconnect();
    }

    #[Test]
    public function a_refused_api_key_stops_the_client_and_an_api_that_is_down_does_not(): void
    {
        foreach ([[new AuthenticationError('revoked'), false], [new ServerError('down', 503), true], [new NetworkError('refused'), true]] as [$error, $goesOn]) {
            $client = new WebSocketClient(wsUrl: 'wss://api.test', tokenProvider: static fn () => throw $error);
            $this->setProperty($client, 'running', true);

            $this->invoke($client, 'openConnection');

            $this->assertSame($goesOn, $this->propertyValue($client, 'running'));
            $this->assertSame($goesOn ? null : $error, $this->propertyValue($client, 'stopError'));
            $client->disconnect();
        }
    }

    #[Test]
    public function a_status_change_is_found_under_both_names(): void
    {
        foreach (['job.status', 'job.status_changed'] as $name) {
            $client = $this->client();
            $fired = 0;
            $client->on($name, static function () use (&$fired): void {
                $fired++;
            });

            $this->invokeHandleMessage($client, '{"type":"JobStatusChange","data":{"job_id":"j"}}');

            $this->assertSame(1, $fired, $name);
        }
    }

    #[Test]
    public function the_unified_subscriptions_deliver_the_name_of_the_sse_stream_beside_the_old_type(): void
    {
        $wrap = static function (?string $field = null, ?string $value = null): array {
            $seen = [];
            $callback = (new ReflectionMethod(SpooledRealtime::class, 'asStreamEvents'))->invoke(null, static function (array $event) use (&$seen): void {
                $seen[] = $event;
            }, $field, $value);
            foreach ([
                ['type' => 'Ping', 'data' => ['timestamp' => 't']],
                ['type' => 'JobFailed', 'data' => ['job_id' => 'j', 'queue_name' => 'q']],
                ['type' => 'JobStatusChange', 'data' => ['job_id' => 'k', 'queue_name' => 'r']],
                ['type' => 'Error', 'data' => ['message' => 'm']],
            ] as $message) {
                $callback($message);
            }

            return $seen;
        };

        $sse = new SseClient('https://api.test');
        $frame = "event: job.failed\ndata: {\"type\":\"JobFailed\",\"data\":{\"job_id\":\"j\",\"queue_name\":\"q\"}}\n";
        $expected = (new ReflectionMethod($sse, 'parseEvent'))->invoke($sse, $frame);

        foreach ([$wrap(), $wrap('queue_name', 'q'), $wrap('job_id', 'j')] as $seen) {
            // Programs that compare with the type of the raw message go on working,
            // and those that use the ping as a clock still get it.
            $this->assertSame('Ping', $seen[0]['type']);
            $this->assertSame('ping', $seen[0]['name']);
            $this->assertSame('JobFailed', $seen[1]['type']);
            // Everything else is the same on both transports.
            $this->assertEquals(['type' => 'JobFailed'] + $expected, $seen[1]);
        }
        $this->assertSame('job.failed', $expected['name']);
        $this->assertSame('job.failed', $expected['type']);

        $this->assertSame(['ping', 'job.failed', 'job.status', 'error'], array_column($wrap(), 'name'));
        $this->assertSame(['Ping', 'JobFailed', 'JobStatusChange', 'Error'], array_column($wrap(), 'type'));
        $this->assertSame(['ping', 'job.failed', 'error'], array_column($wrap('queue_name', 'q'), 'name'));
    }

    private function client(): WebSocketClient
    {
        return new WebSocketClient(wsUrl: 'wss://api.test', accessToken: 'jwt');
    }
}
