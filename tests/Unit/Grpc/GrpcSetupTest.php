<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Grpc;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Spooled\Config\ClientOptions;
use Spooled\Grpc\GrpcOptions;
use Spooled\Grpc\SpooledGrpcClient;
use Spooled\SpooledClient;
use Spooled\V1\EnqueueRequest;
use Spooled\V1\EnqueueResponse;
use Spooled\V1\GetJobRequest;
use Spooled\V1\GetJobResponse;
use Spooled\V1\GetQueueStatsRequest;
use Spooled\V1\GetQueueStatsResponse;
use Spooled\V1\Job;
use Stringable;

require_once __DIR__ . '/../../Support/GrpcStatusStub.php';

/** Stands in for the generated service client. */
final class AnsweringGrpcClient
{
    public ?EnqueueRequest $enqueued = null;

    /** @var array<string, mixed> */
    public array $options = [];

    /** @var list<int> */
    public array $waits = [];

    public function __construct(private readonly ?object $answer = null, private readonly bool $ready = true)
    {
    }

    public function waitForReady(int $micros): bool
    {
        $this->waits[] = $micros;

        return $this->ready;
    }

    /** @param array<string, mixed> $options */
    public function Enqueue(EnqueueRequest $request, array $metadata, array $options): self
    {
        $this->enqueued = $request;
        $this->options = $options;

        return $this;
    }

    public function GetJob(GetJobRequest $request): self
    {
        return $this;
    }

    public function GetQueueStats(GetQueueStatsRequest $request): self
    {
        return $this;
    }

    /** @return array{object, object} */
    public function wait(): array
    {
        return [$this->answer ?? new EnqueueResponse(), (object) ['code' => \Grpc\STATUS_OK, 'details' => '']];
    }
}

final class GrpcSetupTest extends TestCase
{
    // --- Address, TLS and credentials ---

    /** @return array<string, array{ClientOptions, ?string, bool}> */
    public static function addresses(): array
    {
        return [
            'hosted' => [new ClientOptions(apiKey: 'k'), 'grpc.spooled.cloud:443', true],
            'hosted, spelled out' => [new ClientOptions(apiKey: 'k', baseUrl: 'https://API.spooled.cloud/'), 'grpc.spooled.cloud:443', true],
            'own server, own address' => [new ClientOptions(apiKey: 'k', baseUrl: 'https://jobs.test', grpcAddress: 'grpc.jobs.test:443'), 'grpc.jobs.test:443', true],
            'own server, no address' => [new ClientOptions(apiKey: 'k', baseUrl: 'https://jobs.test'), null, true],
        ];
    }

    #[Test]
    #[DataProvider('addresses')]
    public function theKeyOnlyGoesToTheServerItBelongsTo(ClientOptions $clientOptions, ?string $address, bool $secure): void
    {
        $method = new ReflectionMethod(SpooledClient::class, 'defaultGrpcOptions');
        if ($address === null) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('grpcAddress');
        }

        $options = $method->invoke(new SpooledClient($clientOptions));

        $this->assertSame([$address, $secure, 'k'], [$options->address, $options->secure, $options->apiKey]);
    }

    /** A program may use a local server with TLS and root certificates of its own. */
    #[Test]
    #[RequiresPhpExtension('openssl')]
    public function aLocalServerIsAskedWhetherItSpeaksTls(): void
    {
        $options = static fn (string $address): GrpcOptions => (new ReflectionMethod(SpooledClient::class, 'defaultGrpcOptions'))
            ->invoke(new SpooledClient(new ClientOptions(apiKey: 'k', baseUrl: 'http://localhost:8080', grpcAddress: $address)));

        foreach (['tls' => true, 'plain' => false] as $kind => $secure) {
            $server = proc_open([PHP_BINARY, __DIR__ . '/../../Support/local-server.php', $kind], [1 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($server);

            try {
                do {
                    $line = fgets($pipes[1]); // PHP may print a warning of its own first.
                } while ($line !== false && !ctype_digit(trim($line)));
                $port = (int) $line;
                $this->assertGreaterThan(0, $port);
                $this->assertSame($secure, $options("127.0.0.1:{$port}")->secure, $kind);
            } finally {
                proc_terminate($server);
                proc_close($server);
            }
        }

        // Nothing listens there yet: what the program has set up decides.
        $before = getenv('GRPC_DEFAULT_SSL_ROOTS_FILE_PATH');

        try {
            putenv('GRPC_DEFAULT_SSL_ROOTS_FILE_PATH=/etc/own-ca.pem');
            $this->assertTrue($options("127.0.0.1:{$port}")->secure);
        } finally {
            putenv('GRPC_DEFAULT_SSL_ROOTS_FILE_PATH' . ($before === false ? '' : "={$before}"));
        }
    }

    #[Test]
    public function theRequestTimeoutIsTheDeadlineOfACall(): void
    {
        $method = new ReflectionMethod(SpooledClient::class, 'defaultGrpcOptions');
        $options = $method->invoke(new SpooledClient(new ClientOptions(apiKey: 'k', requestTimeout: 7.0)));

        $this->assertSame(['timeout' => 7_000_000], (new SpooledGrpcClient($options))->getCallOptions());
        // Short enough for a web page, too short for a slow complete().
        $short = $method->invoke(new SpooledClient(new ClientOptions(apiKey: 'k', requestTimeout: 0.5)));
        $this->assertSame(5.0, $short->timeout);
        $this->assertSame(['timeout' => 30_000_000], (new SpooledGrpcClient(new GrpcOptions('localhost:1')))->getCallOptions());
        $this->assertSame([], (new SpooledGrpcClient(new GrpcOptions('localhost:1', timeout: 0.0)))->getCallOptions());
    }

    #[Test]
    public function aKeyWithoutTlsIsReported(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                $this->messages[] = "{$level}: {$message}";
            }
        };

        new SpooledGrpcClient(new GrpcOptions('localhost:50051', 'k', secure: false), $logger);
        new SpooledGrpcClient(new GrpcOptions('grpc.jobs.test:443', 'k'), $logger);
        $this->assertSame([], $logger->messages);

        new SpooledGrpcClient(new GrpcOptions('grpc.jobs.test:80', 'k', secure: false), $logger);
        $this->assertCount(1, $logger->messages);
        $this->assertStringContainsString('without TLS', $logger->messages[0]);
    }

    #[Test]
    public function aFailedStartIsNotKept(): void
    {
        if (SpooledGrpcClient::isAvailable()) {
            $this->markTestSkipped('needs a PHP without the grpc extension');
        }
        $client = new SpooledClient(new ClientOptions(apiKey: 'k'));

        for ($i = 0; $i < 2; $i++) {
            try {
                $client->grpc()->queue->enqueue(['queue' => 'q']);
                $this->fail('there is no extension');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('ext-grpc', $e->getMessage());
            }
        }
    }

    #[Test]
    #[RequiresPhpExtension('grpc')]
    #[RequiresPhpExtension('protobuf')]
    public function otherOptionsReplaceTheClient(): void
    {
        $client = new SpooledClient(new ClientOptions(apiKey: 'k'));
        $first = $client->grpc(new GrpcOptions('localhost:1', 'k', false));

        $this->assertSame($first, $client->grpc());
        $this->assertSame($first, $client->grpc(new GrpcOptions('localhost:1', 'k', false)));
        $second = $client->grpc(new GrpcOptions('localhost:2', 'k', false));
        $this->assertNotSame($first, $second);
        $this->assertSame($second, $client->grpc());
        $client->close();
    }

    // --- Waiting for the server ---

    #[Test]
    #[RequiresPhpExtension('grpc')]
    #[RequiresPhpExtension('protobuf')]
    public function waitingForReadyWaitsAndHonoursTheDeadline(): void
    {
        $queue = new AnsweringGrpcClient();
        $this->client($queue)->waitForReady(new DateTimeImmutable('+5 seconds'));
        $this->assertEqualsWithDelta(5_000_000, $queue->waits[0], 500_000);

        $this->expectException(RuntimeException::class);
        $this->client(new AnsweringGrpcClient(ready: false))->waitForReady(new DateTimeImmutable('+1 second'));
    }

    #[Test]
    #[RequiresPhpExtension('grpc')]
    #[RequiresPhpExtension('protobuf')]
    public function aDeadAddressIsNotReady(): void
    {
        $startedAt = microtime(true);

        try {
            (new SpooledGrpcClient(new GrpcOptions('localhost:1', 'k', false)))->waitForReady(new DateTimeImmutable('+1 second'));
            $this->fail('nothing listens on port 1');
        } catch (RuntimeException) {
            $this->assertGreaterThan(0.8, microtime(true) - $startedAt);
        }
    }

    // --- Data ---

    #[Test]
    public function enqueueSendsTagsAndTheScheduledTime(): void
    {
        $transport = new AnsweringGrpcClient();

        $this->client($transport)->queue?->enqueue([
            'queue' => 'q',
            'payload' => ['a' => ['b' => 1]],
            'tags' => ['env' => 'prod', 'attempt' => 2],
            'scheduledFor' => new DateTimeImmutable('2027-01-01T00:00:00Z'),
        ]);

        $this->assertSame(['attempt' => '2', 'env' => 'prod'], $this->sorted(iterator_to_array($transport->enqueued->getTags())));
        $this->assertSame(1798761600, (int) $transport->enqueued->getScheduledAt()->getSeconds());
        $this->assertSame('{"a":{"b":1}}', $transport->enqueued->getPayload()->serializeToJsonString());
        $this->assertSame(30_000_000, $transport->options['timeout']);
    }

    #[Test]
    public function aPayloadThatGrpcCannotCarryIsRefused(): void
    {
        foreach (['text', 5, true, [1, 2]] as $payload) {
            $transport = new AnsweringGrpcClient();

            try {
                $this->client($transport)->queue?->enqueue(['queue' => 'q', 'payload' => $payload]);
                $this->fail('sent ' . json_encode($payload));
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Use REST', $e->getMessage());
                $this->assertNull($transport->enqueued);
            }
        }

        $transport = new AnsweringGrpcClient();
        $this->client($transport)->queue?->enqueue(['queue' => 'q']);
        $this->assertSame('{}', $transport->enqueued->getPayload()->serializeToJsonString());
    }

    #[Test]
    public function aJobHasAllItsFields(): void
    {
        $job = new Job();
        $job->mergeFromJsonString((string) json_encode([
            'id' => 'j', 'queueName' => 'q', 'status' => 'JOB_STATUS_COMPLETED', 'payload' => ['n' => 1], 'result' => ['ok' => true],
            'lastError' => 'earlier', 'priority' => 4, 'timeoutSeconds' => 60, 'createdAt' => '2027-01-01T00:00:00.500Z',
            'completedAt' => '2027-01-01T00:01:00Z', 'assignedWorkerId' => 'w', 'leaseId' => 'l',
        ]));
        $answer = new GetJobResponse();
        $answer->setJob($job);

        $read = $this->client(new AnsweringGrpcClient($answer))->queue?->getJob('j')['job'];

        $this->assertSame(['n' => 1], $read['payload']);
        $this->assertSame(['ok' => true], $read['result']);
        $this->assertSame(['earlier', 4, 60, 'w', 'l'], [$read['lastError'], $read['priority'], $read['timeoutSeconds'], $read['assignedWorkerId'], $read['leaseId']]);
        $this->assertSame(['2027-01-01T00:00:00.500000Z', '2027-01-01T00:01:00.000000Z', null], [$read['createdAt'], $read['completedAt'], $read['startedAt']]);
    }

    #[Test]
    public function queueStatisticsAreComplete(): void
    {
        $answer = new GetQueueStatsResponse();
        $answer->setQueueName('q');
        $answer->setScheduled(3);
        $answer->setTotal(9);
        $answer->setMaxAgeMs(1500);

        $stats = $this->client(new AnsweringGrpcClient($answer))->queue?->getStats(['queue' => 'q']);

        $this->assertEquals([3, 9, 1500], [$stats['scheduled'], $stats['total'], $stats['maxAgeMs']]);
    }

    private function client(AnsweringGrpcClient $transport): SpooledGrpcClient
    {
        $client = new SpooledGrpcClient(new GrpcOptions('localhost:1', 'k', secure: false));
        foreach (['queueClient', 'workerClient'] as $name) {
            (new ReflectionClass($client))->getProperty($name)->setValue($client, $transport);
        }

        return $client;
    }

    /**
     * @param array<string, string> $map
     * @return array<string, string>
     */
    private function sorted(array $map): array
    {
        ksort($map);

        return $map;
    }
}
