<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Http;

use DateTimeImmutable;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Spooled\Config\CircuitBreakerConfig;
use Spooled\Config\ClientOptions;
use Spooled\Config\RetryConfig;
use Spooled\Errors\CircuitBreakerOpenError;
use Spooled\Errors\ConflictError;
use Spooled\Errors\NotFoundError;
use Spooled\Errors\RateLimitError;
use Spooled\Errors\ServerError;
use Spooled\Errors\SpooledError;
use Spooled\Errors\TimeoutError;
use Spooled\Http\HttpClient;
use Spooled\Resources\AdminResource;
use Spooled\Resources\ApiKeysResource;
use Spooled\Resources\AuthResource;
use Spooled\Resources\JobsResource;
use Spooled\Resources\MetricsResource;
use Spooled\Resources\OrganizationsResource;
use Spooled\Resources\QueuesResource;
use Spooled\Resources\SchedulesResource;
use Spooled\Resources\WebhooksResource;
use Spooled\Resources\WorkersResource;
use Spooled\Resources\WorkflowsResource;
use Spooled\Tests\Support\GuzzleFailure;
use Spooled\Tests\Support\HttpClientFactory;
use Throwable;

/**
 * What the client does with redirects, lost answers, waits the server asks for,
 * an open circuit breaker and answers that are not the API's.
 */
#[CoversClass(HttpClient::class)]
final class TransportTest extends TestCase
{
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    // --- Redirects ---

    /** @return array<string, array{int}> */
    public static function redirects(): array
    {
        return ['301' => [301], '302' => [302], '303' => [303], '307' => [307], '308' => [308]];
    }

    #[Test]
    #[DataProvider('redirects')]
    public function aRedirectIsAnErrorAndNothingIsSentToItsTarget(int $status): void
    {
        $calls = [
            static fn (HttpClient $http) => (new JobsResource($http))->create(['queue' => 'q', 'payload' => ['a' => 1]]),
            static fn (HttpClient $http) => (new AdminResource($http, 'admin-secret'))->deleteOrganization('org1'),
            static fn (HttpClient $http) => (new MetricsResource($http))->get(),
            static fn (HttpClient $http) => $http->postRaw('webhooks/o/custom', '{}', [], ['X-Webhook-Token' => 't']),
        ];

        foreach ($calls as $call) {
            $http = $this->http([
                new Response($status, ['Location' => 'https://user:pw@other.test/api/v1/jobs?token=secret#x']),
                new Response(200, [], '{"id":"job_1"}'),
            ]);

            $error = $this->errorOf(static fn () => $call($http));

            $this->assertInstanceOf(SpooledError::class, $error);
            $this->assertCount(1, $this->history, 'the redirect was followed');
            $this->assertSame('REDIRECT', $error->errorCode);
            $this->assertSame($status, $error->statusCode);
            $this->assertStringContainsString('https://other.test/api/v1/jobs', $error->getMessage());
            $this->assertStringNotContainsString('secret', $error->getMessage());
            $this->assertStringNotContainsString('pw', $error->getMessage());
            $this->assertSame(0, $http->getCircuitBreaker()->getFailureCount());
        }
    }

    #[Test]
    public function aRelativeRedirectNamesTheFullTarget(): void
    {
        $http = $this->http([new Response(301, ['Location' => '/v2/jobs/'])]);

        $error = $this->errorOf(static fn () => (new JobsResource($http))->list());

        $this->assertStringContainsString('http://api.test/v2/jobs/', (string) $error?->getMessage());
    }

    // --- Circuit breaker ---

    #[Test]
    public function acksAndHeartbeatsPassAnOpenBreaker(): void
    {
        $down = array_fill(0, 5, new Response(503, [], '{"message":"down"}'));
        $http = $this->http([...$down, ...array_fill(0, 4, new Response(200, [], '{"success":true}'))], RetryConfig::disabled());
        $jobs = new JobsResource($http);

        for ($i = 0; $i < 5; $i++) {
            $this->assertInstanceOf(ServerError::class, $this->errorOf(static fn () => $jobs->list()));
        }
        $this->assertInstanceOf(CircuitBreakerOpenError::class, $this->errorOf(static fn () => $jobs->list()));

        $lease = ['workerId' => 'w', 'leaseId' => 'l'];
        $this->assertTrue($jobs->complete('j', $lease)['success']);
        $this->assertTrue($jobs->fail('j', $lease + ['error' => 'x'])['success']);
        $this->assertTrue($jobs->heartbeat('j', $lease)['success']);
        (new WorkersResource($http))->heartbeat('w', ['currentJobs' => 0]);

        $this->assertCount(9, $this->history);
        $this->assertInstanceOf(CircuitBreakerOpenError::class, $this->errorOf(static fn () => $jobs->list()));
    }

    #[Test]
    public function failedAcksDoNotOpenTheBreakerForOtherCalls(): void
    {
        $http = $this->http(
            [...array_fill(0, 6, new Response(500, [], '{}')), new Response(200, [], '[]')],
            RetryConfig::disabled(),
        );
        $jobs = new JobsResource($http);

        for ($i = 0; $i < 6; $i++) {
            $this->assertInstanceOf(ServerError::class, $this->errorOf(static fn () => $jobs->complete('j', [])));
        }

        $this->assertSame([], $jobs->list()->jobs);
    }

    // --- Retry-After ---

    #[Test]
    public function retryAfterOnA503IsWaitedFor(): void
    {
        $http = $this->http([
            new Response(503, ['Retry-After' => '1'], '{"message":"try again"}'),
            new Response(200, [], '[]'),
        ]);

        $startedAt = microtime(true);
        (new JobsResource($http))->list();

        $this->assertGreaterThanOrEqual(0.95, microtime(true) - $startedAt);
        $this->assertCount(2, $this->history);
    }

    #[Test]
    public function aWaitLongerThanTheRetrySettingsAllowIsLeftToTheCaller(): void
    {
        foreach ([[429, RateLimitError::class], [503, ServerError::class]] as [$status, $class]) {
            $http = $this->http(
                [new Response($status, ['Retry-After' => '3600'], '{}'), new Response(200, [], '[]')],
                new RetryConfig(maxRetries: 3, maxDelay: 30.0),
            );

            $startedAt = microtime(true);
            $error = $this->errorOf(static fn () => (new JobsResource($http))->list());

            $this->assertInstanceOf($class, $error);
            $this->assertSame(3600.0, $error->retryAfter);
            $this->assertCount(1, $this->history);
            $this->assertLessThan(20.0, microtime(true) - $startedAt);
        }
    }

    #[Test]
    public function anAcknowledgementDoesNotWaitLongerThanTheRetrySettingsSay(): void
    {
        // It must arrive before the lease ends; the server's hour is not an option.
        foreach (['complete', 'fail', 'heartbeat'] as $call) {
            $http = $this->http([
                new Response(429, ['Retry-After' => '3600'], '{}'),
                new Response(503, ['Retry-After' => '3600'], '{}'),
                new Response(200, [], '{"success":true}'),
            ]);

            $startedAt = microtime(true);
            $this->assertTrue((new JobsResource($http))->{$call}('j', [])['success']);

            $this->assertCount(3, $this->history);
            $this->assertLessThan(20.0, microtime(true) - $startedAt);
        }
    }

    #[Test]
    public function aHeaderGivenAsANumberIsSentAsText(): void
    {
        // Guzzle 7 took it, Guzzle 8 refuses anything but text.
        $handler = HandlerStack::create(new MockHandler([new Response(200, [], '[]')]));
        $sent = null;
        $handler->push(Middleware::tap(function (RequestInterface $request) use (&$sent): void {
            $sent = $request->getHeaderLine('X-Version');
        }));
        $http = new HttpClient(new ClientOptions(apiKey: 'sp_test_key', headers: ['X-Version' => 1]), null, $handler);

        (new JobsResource($http))->list();

        $this->assertSame('1', $sent);
    }

    // --- Timeouts ---

    #[Test]
    public function aTimeoutIsRecognisedByItsNumberNotByItsWording(): void
    {
        $request = new Request('GET', 'http://api.test');
        $reworded = 'cURL error 28: Connection timeout after 10001 ms';
        foreach ([
            GuzzleFailure::withoutAnswer($reworded, $request, 28),
            GuzzleFailure::withoutAnswer('cURL error 28: Zeitlimit erreicht', $request, 28),
        ] as $cause) {
            $http = $this->http([$cause], RetryConfig::disabled());

            $this->assertInstanceOf(TimeoutError::class, $this->errorOf(static fn () => (new JobsResource($http))->list()));
        }
    }

    #[Test]
    public function anAnswerThatBreaksOffIsANetworkErrorNotAnOddStatus(): void
    {
        $cut = GuzzleFailure::answerCutOff('cURL error 18: transfer closed', new Request('GET', 'http://api.test'), 18);
        $http = $this->http([$cut, new Response(200, [], '[]')]);

        $this->assertSame([], (new JobsResource($http))->list()->jobs);
        $this->assertCount(2, $this->history);
    }

    // --- An answer that was lost ---

    /** @return array<string, array{Throwable|Response, bool}> */
    public static function firstAttempts(): array
    {
        $request = new Request('POST', 'http://api.test');

        return [
            'the connection dropped' => [GuzzleFailure::withoutAnswer('cURL error 52: Empty reply', $request, 52), true],
            'a timeout' => [GuzzleFailure::withoutAnswer('cURL error 28: Operation timed out', $request, 28), true],
            'a gateway error' => [new Response(502, [], '<html>'), true],
            'rate limited' => [new Response(429, [], '{"message":"slow down"}'), false],
            'never connected' => [GuzzleFailure::withoutAnswer('cURL error 7: refused', $request, 7), false],
        ];
    }

    #[Test]
    #[DataProvider('firstAttempts')]
    public function aCompleteThatLandedWithoutAnAnswerIsASuccess(Throwable|Response $first, bool $mayHaveLanded): void
    {
        $http = $this->http([$first, $this->conflict('Job is already completed')]);

        $result = null;
        $error = $this->errorOf(static function () use ($http, &$result): void {
            $result = (new JobsResource($http))->complete('j', ['workerId' => 'w', 'leaseId' => 'l']);
        });

        if ($mayHaveLanded) {
            $this->assertNull($error);
            $this->assertSame(['success' => true], $result);
        } else {
            $this->assertInstanceOf(ConflictError::class, $error);
        }
    }

    #[Test]
    public function aRefusedCompleteStaysAnErrorWhenNothingWasLostOrTheLeaseIsGone(): void
    {
        $lost = new Response(502);
        foreach ([
            [$this->conflict('Job is already completed')],
            [$lost, $this->conflict('Job is already deadletter')],
            [$lost, $this->conflict('Job lease expired before completion', 'LEASE_EXPIRED')],
        ] as $answers) {
            $http = $this->http($answers);

            $this->assertInstanceOf(
                ConflictError::class,
                $this->errorOf(static fn () => (new JobsResource($http))->complete('j', [])),
            );
        }
    }

    #[Test]
    public function aFailThatLandedWithoutAnAnswerIsRecognisedByTheStoredError(): void
    {
        foreach ([$this->conflict('Job is already deadletter'), $this->conflict('no lease', 'LEASE_EXPIRED'), new Response(404, [], '{"code":"NOT_FOUND","message":"Resource not found"}')] as $refusal) {
            foreach ([['boom', null], ['something older', $refusal->getStatusCode()]] as [$stored, $expected]) {
                $http = $this->http([
                    new Response(502),
                    $refusal,
                    new Response(200, [], json_encode(['id' => 'j', 'status' => 'scheduled', 'last_error' => $stored])),
                ]);

                $error = $this->errorOf(static fn () => (new JobsResource($http))->fail('j', ['error' => " boom\n"]));

                $this->assertSame($expected, $error instanceof SpooledError ? $error->statusCode : null);
            }
        }
    }

    // --- An answer that is not the API's ---

    #[Test]
    public function anAcknowledgementIsRepeatedWhenAProxyAnswersForTheApi(): void
    {
        foreach (['complete', 'fail', 'heartbeat'] as $call) {
            $http = $this->http([
                new Response(404, [], "404 page not found\n"),
                new Response(302, ['Location' => '/maintenance']),
                new Response(200, [], '<html>'),
                new Response(200, [], '{"success":true}'),
            ]);

            $this->assertTrue((new JobsResource($http))->{$call}('j', [])['success']);
            $this->assertCount(4, $this->history);
        }
    }

    #[Test]
    public function aProxysNotFoundIsRetriedLikeAGatewayErrorAndSaysNothingAboutTheRow(): void
    {
        $lost = static fn (): Response => new Response(404, [], '404 page not found');

        $http = $this->http([$lost(), new Response(200, [], '{"id":"j"}')]);
        $this->assertSame('j', (new JobsResource($http))->get('j')->id);

        // The first answer was lost, but nothing says that the row is gone.
        $error = $this->errorOf(fn () => (new SchedulesResource($this->http([new Response(502), $lost(), $lost(), $lost()])))->delete('s'));
        $this->assertInstanceOf(NotFoundError::class, $error);
        $this->assertTrue($error->isForeignAnswer());

        // A POST that may not be repeated is not.
        $http = $this->http([$lost(), new Response(201, [], '{"id":"j"}')]);
        $this->assertInstanceOf(NotFoundError::class, $this->errorOf(static fn () => (new JobsResource($http))->create(['queue' => 'q', 'payload' => []])));
        $this->assertCount(1, $this->history);
    }

    #[Test]
    public function aRefusalThatAProxyRepeatsForeverIsNotRetried(): void
    {
        $http = $this->http([new Response(413, [], '<html>'), new Response(200, [], '{"success":true}')]);

        $this->errorOf(static fn () => (new JobsResource($http))->complete('j', ['result' => 'x']));
        $this->assertCount(1, $this->history);
    }

    #[Test]
    public function aDeleteThatLandedWithoutAnAnswerIsASuccess(): void
    {
        $gone = static fn (): Response => new Response(404, [], '{"code":"NOT_FOUND","message":"Resource not found"}');
        $calls = [
            static fn (HttpClient $http) => (new SchedulesResource($http))->delete('s'),
            static fn (HttpClient $http) => (new WebhooksResource($http))->delete('w'),
            static fn (HttpClient $http) => (new ApiKeysResource($http))->delete('k'),
            static fn (HttpClient $http) => (new QueuesResource($http))->delete('q'),
            static fn (HttpClient $http) => (new OrganizationsResource($http))->delete('o'),
            static fn (HttpClient $http) => (new AdminResource($http))->deleteOrganization('o'),
        ];
        foreach ($calls as $call) {
            $this->assertNull($this->errorOf(fn () => $call($this->http([new Response(502), $gone()]))));
            $this->assertInstanceOf(NotFoundError::class, $this->errorOf(fn () => $call($this->http([$gone()]))));
        }
    }

    #[Test]
    public function aCancelThatLandedWithoutAnAnswerReturnsTheCancelledJob(): void
    {
        $refused = $this->conflict('Job cannot be cancelled (not in pending or scheduled state)');
        $row = static fn (string $status): Response => new Response(200, [], '{"id":"j","status":"' . $status . '"}');

        foreach ([JobsResource::class => 'cancel', AdminResource::class => 'cancelJob'] as $class => $method) {
            $http = $this->http([new Response(502), $refused, $row('cancelled')]);
            $this->assertSame('cancelled', (new $class($http))->{$method}('j')->status);

            $http = $this->http([new Response(502), $refused, $row('processing')]);
            $this->assertInstanceOf(ConflictError::class, $this->errorOf(static fn () => (new $class($http))->{$method}('j')));

            $http = $this->http([$refused, $row('cancelled')]);
            $this->assertInstanceOf(ConflictError::class, $this->errorOf(static fn () => (new $class($http))->{$method}('j')));
        }
    }

    // --- Answers that are not the API's ---

    #[Test]
    public function a200ThatIsNotTheApisJsonIsNotASuccess(): void
    {
        $calls = [
            static fn (HttpClient $http) => (new JobsResource($http))->create(['queue' => 'q', 'payload' => []]),
            static fn (HttpClient $http) => (new JobsResource($http))->get('j'),
            static fn (HttpClient $http) => (new JobsResource($http))->retry('j'),
            static fn (HttpClient $http) => (new WorkersResource($http))->register(['queueName' => 'q']),
            static fn (HttpClient $http) => (new SchedulesResource($http))->create(['name' => 's']),
            static fn (HttpClient $http) => (new WorkflowsResource($http))->create(['name' => 'w', 'jobs' => []]),
            static fn (HttpClient $http) => (new AuthResource($http))->login('sp_test_key'),
        ];

        foreach (['<html>login</html>', '"ok"', '42', '', '{}'] as $body) {
            foreach ($calls as $call) {
                $http = $this->http([new Response(200, ['Content-Type' => 'text/html'], $body)]);

                $error = $this->errorOf(static fn () => $call($http));

                $this->assertInstanceOf(SpooledError::class, $error, "accepted: {$body}");
                $this->assertSame('INVALID_RESPONSE', $error->errorCode);
                $this->assertCount(1, $this->history);
            }
        }

        $http = $this->http(array_map(static fn (): Response => new Response(200, [], '<html>login</html>'), range(1, 4)));
        $this->assertSame('INVALID_RESPONSE', $this->errorOf(static fn () => (new JobsResource($http))->complete('j', []))?->errorCode);
        $this->assertCount(4, $this->history, 'an acknowledgement is worth trying again');
    }

    #[Test]
    public function anEmptyAnswerStaysFineWhereTheApiSendsNone(): void
    {
        (new WorkersResource($this->http([new Response(200)])))->heartbeat('w', ['currentJobs' => 0]);
        $this->assertTrue((new SchedulesResource($this->http([new Response(204)])))->delete('s')->success);
    }

    // --- Request encoding ---

    #[Test]
    public function datesAreSentAsRfc3339(): void
    {
        $at = new DateTimeImmutable('2027-01-01T02:00:00+02:00');
        $http = $this->http(array_fill(0, 3, new Response(200, [], '{"id":"x"}')));
        $jobs = new JobsResource($http);

        $jobs->create(['queue' => 'q', 'payload' => ['mine' => ['date' => 1]], 'scheduledAt' => $at, 'expiresAt' => $at]);
        $jobs->bulkEnqueue(['queue' => 'q', 'jobs' => [['payload' => [], 'scheduledAt' => $at]]]);
        $jobs->getStats(['since' => $at]);

        $this->assertSame('2027-01-01T00:00:00.000000Z', $this->sentBody(0)['scheduled_at']);
        $this->assertSame('2027-01-01T00:00:00.000000Z', $this->sentBody(0)['expires_at']);
        $this->assertSame('2027-01-01T00:00:00.000000Z', $this->sentBody(1)['jobs'][0]['scheduled_at']);
        $this->assertSame('since=2027-01-01T00%3A00%3A00.000000Z', $this->history[2]['request']->getUri()->getQuery());
    }

    #[Test]
    public function emptyMetadataIsAnObject(): void
    {
        $http = $this->http([new Response(200, [], '{"id":"w"}')]);

        (new WorkersResource($http))->register(['queueName' => 'q', 'metadata' => []]);

        $this->assertSame('{"queue_name":"q","metadata":{}}', (string) $this->history[0]['request']->getBody());
    }

    #[Test]
    public function anIntegerTooLargeForPhpKeepsItsDigits(): void
    {
        $http = $this->http([new Response(200, [], '{"id":"j","payload":{"big":12345678901234567890,"max":9223372036854775807}}')]);

        $payload = (new JobsResource($http))->get('j')->payload;

        $this->assertSame(['big' => '12345678901234567890', 'max' => PHP_INT_MAX], $payload);
    }

    // --- Base URL ---

    #[Test]
    public function aPathInTheBaseUrlIsKept(): void
    {
        foreach ([
            'https://host.test' => 'https://host.test/api/v1/jobs',
            'https://host.test/' => 'https://host.test/api/v1/jobs',
            "https://host.test\n" => 'https://host.test/api/v1/jobs',
            'https://host.test/spooled' => 'https://host.test/spooled/api/v1/jobs',
            'https://host.test/spooled/' => 'https://host.test/spooled/api/v1/jobs',
            // The part that the client adds itself may be there already.
            'https://host.test/api' => 'https://host.test/api/v1/jobs',
            'https://host.test/API/v1/' => 'https://host.test/api/v1/jobs',
            'https://host.test/spooled/api/v1' => 'https://host.test/spooled/api/v1/jobs',
            'https://api.host.test' => 'https://api.host.test/api/v1/jobs',
        ] as $baseUrl => $expected) {
            $http = HttpClientFactory::create([new Response(200, [], '[]')], $this->history, baseUrl: $baseUrl);

            (new JobsResource($http))->list();

            $this->assertSame($expected, (string) $this->history[0]['request']->getUri());
        }
    }

    // --- Helpers ---

    /** @param list<Throwable|Response> $answers */
    private function http(array $answers, ?RetryConfig $retry = null): HttpClient
    {
        return HttpClientFactory::create($answers, $this->history, $retry, new CircuitBreakerConfig(failureThreshold: 5));
    }

    private function conflict(string $message, string $code = 'CONFLICT'): Response
    {
        return new Response(409, [], (string) json_encode(['code' => $code, 'message' => $message]));
    }

    private function errorOf(callable $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function sentBody(int $index): array
    {
        return json_decode((string) $this->history[$index]['request']->getBody(), true);
    }
}
