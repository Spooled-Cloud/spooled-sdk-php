<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spooled\Config\ClientOptions;
use Spooled\Http\HttpClient;
use Spooled\SpooledClient;

/**
 * cURL sends a request again on its own when a kept-alive connection breaks
 * before an answer has begun, also a POST that the server has carried out. This
 * needs a real server and a real connection.
 */
#[CoversClass(HttpClient::class)]
#[RequiresPhpExtension('curl')]
final class BrokenConnectionTest extends TestCase
{
    /** @return array<string, array{callable(SpooledClient): mixed, int}> The call, and how often the server may get it */
    public static function calls(): array
    {
        $job = ['queue' => 'q', 'payload' => ['n' => 1]];

        return [
            'a job' => [static fn (SpooledClient $c) => $c->jobs->create($job), 1],
            // Guzzle streams a body of this size, and has a way of its own to send it again.
            'a job of more than 1 MB' => [static fn (SpooledClient $c) => $c->jobs->create(['payload' => str_repeat('x', 1_200_000)] + $job), 1],
            'a batch' => [static fn (SpooledClient $c) => $c->jobs->bulkEnqueue(['queue' => 'q', 'jobs' => [['payload' => 1]]]), 1],
            'a schedule run' => [static fn (SpooledClient $c) => $c->schedules->trigger('s'), 1],
            // The API recognises these when they come twice, so the connection is used again.
            'a job with an idempotency key' => [static fn (SpooledClient $c) => $c->jobs->create(['idempotencyKey' => 'k'] + $job), 2],
            'a completion' => [static fn (SpooledClient $c) => $c->jobs->complete('j', []), 2],
        ];
    }

    /** @param callable(SpooledClient): mixed $call */
    #[Test]
    #[DataProvider('calls')]
    public function whatMustNotRunTwiceIsSentOnce(callable $call, int $times): void
    {
        $server = proc_open([PHP_BINARY, __DIR__ . '/../../Support/hanging-up-server.php'], [1 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($server);

        try {
            $port = $this->line($pipes[1], '/^\d+$/');
            $client = new SpooledClient(new ClientOptions(apiKey: 'sp_test_key', baseUrl: "http://127.0.0.1:{$port}"));

            // Leaves a connection behind that is used again, and breaks then.
            $client->jobs->get('j');
            $this->line($pipes[1], '/^GET /');
            $call($client);
            $client->jobs->get('last');

            $posts = 0;
            while (!str_contains($line = $this->line($pipes[1], '~^(POST|GET /api/v1/jobs/last) ~'), 'last')) {
                $posts++;
            }
            $this->assertSame($times, $posts);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** @param resource $output */
    private function line($output, string $pattern): string
    {
        do {
            $line = fgets($output);
            $this->assertIsString($line, 'the server has ended');
        } while (preg_match($pattern, trim($line)) !== 1); // PHP may print warnings of its own.

        return trim($line);
    }
}
