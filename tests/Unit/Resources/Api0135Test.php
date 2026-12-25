<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Resources;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spooled\Errors\RateLimitError;
use Spooled\Resources\JobsResource;
use Spooled\Resources\SchedulesResource;
use Spooled\Resources\WorkersResource;
use Spooled\Tests\Support\HttpClientFactory;

require_once __DIR__ . '/../../Support/HttpClientFactory.php';

/** Release, and the fields and the paging that API 0.1.135 added. */
final class Api0135Test extends TestCase
{
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    /** @param array<mixed> $body */
    private static function answer(array $body, array $headers = []): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'] + $headers, (string) json_encode($body));
    }

    #[Test]
    public function release_sends_the_claim(): void
    {
        $http = HttpClientFactory::create([self::answer(['success' => true]), self::answer(['success' => true])], $this->history);
        $jobs = new JobsResource($http);

        $this->assertSame(['success' => true], $jobs->release('job_1', ['workerId' => 'w1', 'leaseId' => 'l1']));
        $jobs->release('job_1', ['workerId' => 'w1', 'leaseId' => 'l1'], 1.5);

        foreach ($this->history as $sent) {
            $this->assertSame('POST', $sent['request']->getMethod());
            $this->assertSame('/api/v1/jobs/job_1/release', $sent['request']->getUri()->getPath());
            $this->assertSame(['worker_id' => 'w1', 'lease_id' => 'l1'], json_decode((string) $sent['request']->getBody(), true));
        }
    }

    /** The worker's release has a deadline: it is sent once, whatever the answer. */
    #[Test]
    public function release_with_a_time_limit_is_not_repeated(): void
    {
        $http = HttpClientFactory::create([
            new Response(429, ['Retry-After' => '30'], '{"code":"RATE_LIMIT_EXCEEDED","message":"slow down"}'),
            self::answer(['success' => true]),
        ], $this->history);

        try {
            (new JobsResource($http))->release('job_1', ['workerId' => 'w1', 'leaseId' => 'l1'], 2.0);
            $this->fail('expected the 429');
        } catch (RateLimitError) {
            $this->assertCount(1, $this->history);
        }
    }

    #[Test]
    public function the_worker_list_has_pages(): void
    {
        $http = HttpClientFactory::create([
            self::answer([['id' => 'w1']], ['X-Has-More' => 'true']),
            self::answer([['id' => 'w2']]),
        ], $this->history);
        $workers = new WorkersResource($http);

        $this->assertTrue($workers->list(['limit' => 1, 'offset' => 2])->hasMore);
        $this->assertSame('limit=1&offset=2', $this->history[0]['request']->getUri()->getQuery());
        // A server without paging sends no header and everything it gives.
        $this->assertFalse($workers->list(['limit' => 1])->hasMore);
    }

    #[Test]
    public function a_schedule_tells_how_its_last_run_went_and_what_was_not_sent(): void
    {
        $http = HttpClientFactory::create([
            self::answer(['id' => 's1', 'name' => 'n', 'last_run_status' => 'success', 'max_retries' => 0]),
            self::answer(['id' => 's2', 'name' => 'n', 'cron_expression' => '* * * * *', 'last_run_status' => null]),
        ], $this->history);
        $schedules = new SchedulesResource($http);

        $ran = $schedules->get('s1');
        $this->assertSame('success', $ran->lastRunStatus);
        $this->assertTrue($ran->wasSent('maxRetries'));

        $created = $schedules->create(['name' => 'n', 'queueName' => 'q', 'cronExpression' => '* * * * *', 'payloadTemplate' => []]);
        $this->assertNull($created->lastRunStatus);
        $this->assertSame(3, $created->maxRetries);
        $this->assertFalse($created->wasSent('maxRetries'));
        $this->assertTrue($created->wasSent('payload'));
        $this->assertStringNotContainsString('notSent', (string) json_encode($created));
    }

    #[Test]
    public function a_listed_job_has_updated_at_and_says_that_it_has_no_payload(): void
    {
        $http = HttpClientFactory::create([
            self::answer([['id' => 'j1', 'queue_name' => 'q', 'status' => 'pending', 'updated_at' => '2026-12-24T10:00:00Z']]),
        ], $this->history);

        $job = (new JobsResource($http))->list()->jobs[0];

        $this->assertSame('2026-12-24T10:00:00Z', $job->updatedAt);
        $this->assertSame([], $job->payload);
        $this->assertFalse($job->wasSent('payload'));
        $this->assertFalse($job->wasSent('timeoutSeconds'));
        $this->assertTrue($job->wasSent('status'));
    }
}
