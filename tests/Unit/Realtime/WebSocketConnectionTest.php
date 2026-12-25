<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Realtime;

use Closure;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use ReflectionProperty;
use Spooled\Realtime\WebSocketClient;

/**
 * The client with the real connector against a socket on this machine. Needs
 * ratchet/pawl, which only the realtime job of the CI installs.
 */
#[RequiresPhpExtension('pcntl')]
final class WebSocketConnectionTest extends TestCase
{
    /** @var resource */
    private $server;

    /** @var list<resource> */
    private array $sockets = [];

    /** connect() had to be ended from outside. */
    private bool $hung = false;

    protected function setUp(): void
    {
        if (!WebSocketClient::isAvailable()) {
            $this->markTestSkipped('ratchet/pawl is not installed');
        }

        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($server);
        $this->server = $server;
    }

    #[Test]
    public function disconnect_in_the_connected_handler_ends_connect(): void
    {
        $this->serve(static function ($socket, string $request): void {
            preg_match('/^Sec-WebSocket-Key: (\S+)/mi', $request, $key);
            $accept = base64_encode(sha1($key[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            fwrite($socket, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");
        });
        $client = $this->client();
        $connected = 0;
        $client->on('connected', static function () use ($client, &$connected): void {
            $connected++;
            $client->disconnect();
        });

        $this->connect($client);

        $this->assertSame(1, $connected);
        $this->assertFalse($this->hung, 'connect() returns after disconnect()');
    }

    #[Test]
    public function a_handshake_without_an_answer_is_given_up_and_tried_again(): void
    {
        $limits = [];
        $this->serve(function () use (&$client, &$limits): void {
            // The request is there and gets no answer. Instead of waiting, end the wait here.
            $timer = $this->timers($client)['handshake'] ?? null;
            if ($timer !== null) {
                $limits[] = $timer->getInterval();
                ($timer->getCallback())();
            }
        });
        $client = $this->client();
        $errors = [];
        $client->on('error', static function (array $event) use (&$errors): void {
            $errors[] = $event['error']->getMessage();
        });
        $planned = [];
        $client->on('reconnecting', static function (array $event) use ($client, &$planned): void {
            $planned[] = $event['attempt'];
            $client->disconnect();
        });

        $this->connect($client);

        $this->assertSame([30.0], $limits);
        // Once, and without the address: it holds the token.
        $this->assertSame(['No answer to the WebSocket handshake for 30 seconds'], $errors);
        $this->assertSame([1], $planned);
        $this->assertFalse($this->hung);
    }

    #[Test]
    public function disconnect_during_the_handshake_ends_connect(): void
    {
        $this->serve(static function () use (&$client): void {
            $client->disconnect();
        });
        $client = $this->client();
        $events = [];
        foreach (['error', 'reconnecting', 'connected', 'disconnected'] as $name) {
            $client->on($name, static function () use (&$events, $name): void {
                $events[] = $name;
            });
        }

        $this->connect($client);

        $this->assertFalse($this->hung, 'connect() returns after disconnect()');
        $this->assertSame([], $events);
    }

    private function client(): WebSocketClient
    {
        return new WebSocketClient(wsUrl: 'ws://' . stream_socket_get_name($this->server, false), accessToken: 'jwt');
    }

    /**
     * Accept one connection and hand over its request.
     *
     * @param Closure(resource, string): void $answer
     */
    private function serve(Closure $answer): void
    {
        Loop::addReadStream($this->server, function ($server) use ($answer): void {
            Loop::removeReadStream($server);
            $socket = stream_socket_accept($server);
            $this->assertIsResource($socket);
            $this->sockets[] = $socket;
            Loop::addReadStream($socket, static function ($socket) use ($answer): void {
                Loop::removeReadStream($socket);
                $answer($socket, (string) fread($socket, 8192));
            });
        });
    }

    /** connect() blocks: whatever keeps it from returning is ended after a moment. */
    private function connect(WebSocketClient $client): void
    {
        $async = pcntl_async_signals(true);
        // Not a timer of the loop: that would itself keep connect() from returning.
        pcntl_signal(SIGALRM, function () use ($client): void {
            $this->hung = true;
            $client->disconnect();
            Loop::stop();
        });
        pcntl_alarm(3);

        try {
            $client->connect();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
            Loop::removeReadStream($this->server);
        }
    }

    /** @return array<string, TimerInterface> */
    private function timers(WebSocketClient $client): array
    {
        return (new ReflectionProperty($client, 'timers'))->getValue($client);
    }
}
