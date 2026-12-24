<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Realtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spooled\Realtime\SseClient;

/** The client's own HTTP stack against a real socket, without a mock handler. */
final class SseSlowServerTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function framings(): iterable
    {
        yield 'chunked' => ['chunked'];
        yield 'ends with the connection' => ['close'];
    }

    #[Test]
    #[DataProvider('framings')]
    public function aSlowAnswerAndAQuietStreamAreWaitedFor(string $framing): void
    {
        $server = proc_open(
            [PHP_BINARY, __DIR__ . '/../../Support/slow-sse-server.php', $framing],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($server);

        try {
            $client = new SseClient('http://127.0.0.1:' . trim((string) fgets($pipes[1])), apiKey: 'sp_test_key');
            $seen = [];
            $client->subscribe(function (array $event) use (&$seen): void {
                $seen[] = $event['data']['word'] ?? $event['data'];
            });
            $client->on('error', function (array $event) use (&$seen, $client): void {
                $seen[] = $event['error']->getMessage();
                $client->stop();
            });
            // The server closed the stream: the client would connect again.
            $client->on('reconnecting', fn () => $client->stop());

            $client->listen();

            $this->assertSame(['first', 'second'], $seen);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    public function stopIsHeededWhileTheStreamIsQuiet(): void
    {
        $server = proc_open([PHP_BINARY, __DIR__ . '/../../Support/slow-sse-server.php', 'quiet'], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($server);
        $async = pcntl_async_signals(true);

        try {
            $client = new SseClient('http://127.0.0.1:' . trim((string) fgets($pipes[1])), apiKey: 'sp_test_key');
            pcntl_signal(SIGALRM, fn () => $client->stop());
            $client->on('connected', fn () => pcntl_alarm(1));
            $startedAt = microtime(true);

            $client->listen();

            $this->assertLessThan(10.0, microtime(true) - $startedAt);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
            proc_terminate($server);
            proc_close($server);
        }
    }
}
