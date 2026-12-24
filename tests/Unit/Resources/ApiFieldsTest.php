<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Resources;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Spooled\Errors\KeyRotationError;
use Spooled\Errors\RateLimitError;
use Spooled\Errors\ServerError;
use Spooled\Errors\ValidationError;
use Spooled\Http\HttpClient;
use Spooled\Resources\AdminResource;
use Spooled\Resources\ApiKeysResource;
use Spooled\Resources\AuthResource;
use Spooled\Resources\BillingResource;
use Spooled\Resources\JobsResource;
use Spooled\Resources\OrganizationsResource;
use Spooled\Resources\QueuesResource;
use Spooled\Resources\SchedulesResource;
use Spooled\Resources\WorkersResource;
use Spooled\Tests\Support\HttpClientFactory;
use Throwable;

/**
 * What the SDK accepts reaches the API under the API's names, and what the API
 * answers is not lost.
 */
#[CoversNothing]
final class ApiFieldsTest extends TestCase
{
    /** @var array<int, array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    // --- Schedules ---

    #[Test]
    public function a_schedule_is_switched_off_with_enabled_or_paused(): void
    {
        foreach ([[['enabled' => false], false], [['enabled' => true], true], [['paused' => true], false], [['paused' => false], true], [['isActive' => false, 'enabled' => true], false]] as [$params, $active]) {
            (new SchedulesResource($this->http([[200, '{"id":"s"}']])))->update('s', $params);

            $this->assertSame(['is_active' => $active], $this->body(0));
        }
    }

    #[Test]
    public function a_schedule_created_paused_is_paused(): void
    {
        $http = $this->http([[201, '{"id":"s1","name":"n"}'], [200, '{"id":"s1","name":"n","is_active":false}']]);

        $schedule = (new SchedulesResource($http))->create(['name' => 'n', 'queue' => 'q', 'schedule' => '0 0 * * * *', 'payload' => [], 'paused' => true]);

        $this->assertTrue($schedule->paused);
        $this->assertSame('/api/v1/schedules/s1/pause', $this->history[1]['request']->getUri()->getPath());
        $this->assertArrayNotHasKey('paused', $this->body(0));
    }

    #[Test]
    public function a_schedule_run_has_its_duration_and_the_status_of_its_job(): void
    {
        $http = $this->http([[200, (string) json_encode([
            ['id' => 'r1', 'schedule_id' => 's', 'status' => 'completed', 'job_status' => 'completed', 'started_at' => '2026-12-24T10:00:00.250Z', 'completed_at' => '2026-12-24T10:00:02.500Z'],
            ['id' => 'r2', 'schedule_id' => 's', 'status' => 'pending', 'started_at' => '2026-12-24T10:00:00Z'],
        ])]]);

        [$done, $pending] = (new SchedulesResource($http))->history('s');

        $this->assertEqualsWithDelta(2.25, $done->duration, 0.0001);
        $this->assertSame('completed', $done->jobStatus);
        $this->assertNull($pending->duration);
        $this->assertNull($pending->jobStatus);
    }

    // --- Bulk enqueue ---

    #[Test]
    public function the_options_of_each_job_in_a_batch_are_kept(): void
    {
        $at = new DateTimeImmutable('2027-01-01T00:00:00Z');
        $http = $this->http([[200, '{"succeeded":[{"index":0,"job_id":"a","created":true}],"failed":[],"total":1,"success_count":1}']]);

        (new JobsResource($http))->bulkEnqueue(['queue' => 'q', 'defaultMaxRetries' => 1, 'jobs' => [
            ['payload' => ['n' => 1], 'scheduledFor' => $at, 'maxRetries' => 5, 'timeoutSeconds' => 60, 'priority' => 3],
        ]]);

        $this->assertEquals([
            'queue_name' => 'q',
            'default_max_retries' => 5,
            'jobs' => [['payload' => ['n' => 1], 'priority' => 3, 'scheduled_at' => '2027-01-01T00:00:00.000000Z']],
            'default_timeout_seconds' => 60,
        ], $this->body(0));
    }

    #[Test]
    public function jobs_with_different_retries_go_in_batches_of_their_own(): void
    {
        $http = $this->http([
            [200, '{"succeeded":[{"index":0,"job_id":"j0","created":true},{"index":1,"job_id":"j2","created":true}],"failed":[]}'],
            [200, '{"succeeded":[],"failed":[{"index":0,"error":"bad"}]}'],
            [429, '{"message":"daily limit","code":"QUOTA_EXCEEDED"}'],
        ]);

        $result = (new JobsResource($http))->bulkEnqueue([
            ['queue' => 'q', 'payload' => 0],
            ['queue' => 'q', 'payload' => 1, 'maxRetries' => 0],
            ['queue' => 'q', 'payload' => 2],
            ['queue' => 'q', 'payload' => 3, 'maxRetries' => 9],
        ]);

        $this->assertSame([[0, 2], [1], [3]], array_map(fn (int $i): array => array_column($this->body($i)['jobs'], 'payload'), [0, 1, 2]));
        $this->assertSame([null, 0, 9], array_map(fn (int $i): mixed => $this->body($i)['default_max_retries'] ?? null, [0, 1, 2]));
        $this->assertSame([[0, 'j0'], [2, 'j2']], array_map(static fn (array $row): array => [$row['index'], $row['jobId']], $result->succeeded));
        $this->assertSame([[1, 'bad'], [3, 'daily limit']], array_map(static fn (array $row): array => [$row['index'], $row['error']], $result->failed));
        $this->assertSame([4, 2, 2], [$result->total, $result->successCount, $result->failureCount]);
    }

    /** @return array<string, array{array<string, mixed>, class-string<Throwable>}> */
    public static function batchesThatCannotBeSent(): array
    {
        $good = ['payload' => ['n' => 1], 'maxRetries' => 1];

        return [
            'a payload that is no text' => [['jobs' => [$good, ['payload' => ['n' => "\xB1\x31"]]]], InvalidArgumentException::class],
            'no payload' => [['jobs' => [$good, ['priority' => 1]]], ValidationError::class],
            'not a job' => [['jobs' => [$good, 'x']], ValidationError::class],
            'a priority that is no number' => [['jobs' => [$good, ['payload' => 1, 'priority' => 'high']]], ValidationError::class],
            'a key that is no text' => [['jobs' => [$good, ['payload' => 1, 'idempotencyKey' => 7]]], ValidationError::class],
            'a time the API does not read' => [['jobs' => [$good, ['payload' => 1, 'scheduledAt' => 'tomorrow']]], ValidationError::class],
            'a default out of range' => [['defaultMaxRetries' => 500, 'jobs' => [$good, ['payload' => 1]]], ValidationError::class],
            'too many jobs' => [['jobs' => [$good, ...array_fill(0, 100, ['payload' => 1])]], ValidationError::class],
        ];
    }

    /**
     * @param array<string, mixed> $batch
     * @param class-string<Throwable> $class
     */
    #[Test]
    #[DataProvider('batchesThatCannotBeSent')]
    public function a_batch_in_parts_is_checked_before_the_first_part_is_sent(array $batch, string $class): void
    {
        $jobs = new JobsResource($this->http(array_fill(0, 2, [200, '{"succeeded":[{"index":0,"job_id":"j","created":true}],"failed":[]}'])));

        try {
            $jobs->bulkEnqueue(['queue' => 'q'] + $batch);
            $this->fail('accepted');
        } catch (InvalidArgumentException|ValidationError $e) {
            $this->assertInstanceOf($class, $e);
        }

        $this->assertCount(0, $this->history, 'a part of the batch was sent');
    }

    #[Test]
    public function a_part_that_fails_ends_the_batch_and_the_result_says_what_became_of_each_job(): void
    {
        $jobs = array_map(static fn (int $n): array => ['payload' => $n, 'maxRetries' => $n], range(0, 3));
        $created = [200, '{"succeeded":[{"index":0,"job_id":"j0","created":true}],"failed":[]}'];

        // The answer of the second part is lost: its job may exist.
        $result = (new JobsResource($this->http([$created, [502, '<html>'], $created])))->bulkEnqueue(['queue' => 'q', 'jobs' => $jobs]);

        $this->assertCount(2, $this->history);
        $this->assertSame([0], array_column($result->succeeded, 'index'));
        $this->assertSame([1, 2, 3], array_column($result->failed, 'index'));
        $this->assertSame([1 => true], array_filter(array_column($result->failed, 'mayExist', 'index')));
        $this->assertStringContainsString('may exist', $result->failed[0]['error']);
        $this->assertStringContainsString('Not sent', $result->failed[2]['error']);

        // It is refused: nothing of it exists.
        $result = (new JobsResource($this->http([$created, [429, '{"message":"slow down","code":"RATE_LIMIT_EXCEEDED"}'], $created])))->bulkEnqueue(['queue' => 'q', 'jobs' => $jobs]);

        $this->assertCount(2, $this->history);
        $this->assertSame([], array_column($result->failed, 'mayExist'));
        $this->assertSame('slow down', $result->failed[0]['error']);

        // About one part only: in a single request the API would have created the others.
        $refusal = [400, '{"message":"No job in the batch is valid; jobs[0]: Priority must be between -100 and 100","code":"VALIDATION_ERROR"}'];
        $result = (new JobsResource($this->http([$refusal, $created, [413, '{"message":"too large","code":"PAYLOAD_TOO_LARGE"}'], $created])))->bulkEnqueue(['queue' => 'q', 'jobs' => $jobs]);

        $this->assertSame([1, 3], array_column($result->succeeded, 'index'));
        $this->assertSame(
            [['index' => 0, 'error' => 'Priority must be between -100 and 100'], ['index' => 2, 'error' => 'too large']],
            $result->failed,
        );

        try {
            (new JobsResource($this->http([$refusal, $refusal, $refusal, $refusal])))->bulkEnqueue(['queue' => 'q', 'jobs' => $jobs]);
            $this->fail('nothing was created and nothing was thrown');
        } catch (ValidationError $e) {
            $this->assertStringContainsString('No job in the batch is valid', $e->getMessage());
        }

        // Nothing was created: the caller may send the batch again.
        $this->expectException(RateLimitError::class);
        (new JobsResource($this->http([[429, '{"message":"slow down","code":"RATE_LIMIT_EXCEEDED"}'], $created])))->bulkEnqueue(['queue' => 'q', 'jobs' => $jobs]);
    }

    #[Test]
    public function retries_and_timeouts_the_api_does_not_take_are_reported_and_the_job_is_created(): void
    {
        $reported = [];
        set_error_handler(static function (int $level, string $message) use (&$reported): bool {
            $reported[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $http = $this->http([[200, '{"succeeded":[{"index":0,"job_id":"a","created":true},{"index":1,"job_id":"b","created":true}],"failed":[]}'], [200, '{"succeeded":[{"index":0,"job_id":"c","created":true}],"failed":[]}']]);
            $result = (new JobsResource($http))->bulkEnqueue(['queue' => 'q', 'jobs' => [
                ['payload' => 1, 'maxRetries' => 500],
                ['payload' => 2, 'timeoutSeconds' => 0],
                ['payload' => 3, 'maxRetries' => '5'],
            ]]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame(3, $result->successCount);
        $this->assertSame([null, 5], array_map(fn (int $i): mixed => $this->body($i)['default_max_retries'] ?? null, [0, 1]));
        $this->assertCount(2, $reported);
        $this->assertStringContainsString('0 to 100', $reported[0]);
        $this->assertStringContainsString('1 to 86400', $reported[1]);
    }

    #[Test]
    public function arguments_without_a_field_in_the_api_are_reported_not_dropped_in_silence(): void
    {
        $reported = [];
        set_error_handler(static function (int $level, string $message) use (&$reported): bool {
            $reported[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $jobs = new JobsResource($this->http([[200, '{"id":"j"}'], [200, '{}'], [200, '{"id":"j"}']]));
            $jobs->create(['queue' => 'q', 'payload' => [], 'dependencies' => ['p'], 'metadata' => ['a' => 1]]);
            $jobs->bulkEnqueue(['queue' => 'q', 'jobs' => [['payload' => [], 'tags' => ['t'], 'queue' => 'other']]]);
            $this->assertCount(4, $reported);
            $jobs->create(['queue' => 'q', 'payload' => [], 'tags' => ['t'], 'parentJobId' => 'p']);
        } finally {
            restore_error_handler();
        }

        $this->assertCount(4, $reported);
        foreach (['metadata', 'dependencies', 'queueName', 'tags'] as $i => $name) {
            $this->assertStringContainsString("'{$name}' has no effect", $reported[$i]);
        }
    }

    // --- Workers ---

    #[Test]
    public function a_worker_heartbeat_without_arguments_is_complete(): void
    {
        $workers = new WorkersResource($this->http([[200, ''], [200, '']]));

        $workers->heartbeat('w');
        $workers->heartbeat('w', ['currentJobs' => 2]);

        $this->assertSame(['current_jobs' => 0], $this->body(0));
        $this->assertSame(['current_jobs' => 2], $this->body(1));
    }

    #[Test]
    public function a_registered_worker_has_what_was_registered(): void
    {
        $http = $this->http([[201, '{"id":"w1","queue_name":"q","lease_duration_secs":30,"heartbeat_interval_secs":10}']]);

        $worker = (new WorkersResource($http))->register(['queueName' => 'q', 'hostname' => 'host-1', 'maxConcurrency' => 4, 'workerType' => 'php']);

        $this->assertSame(['host-1', 4, 'php', 10], [$worker->hostname, $worker->maxConcurrency, $worker->workerType, $worker->heartbeatIntervalSecs]);
    }

    // --- Lists ---

    #[Test]
    public function the_admin_job_list_takes_the_filters_of_the_job_list(): void
    {
        $http = $this->http([[200, '[{"id":"j"}]', ['X-Has-More' => 'true']]]);

        $list = (new AdminResource($http, 'k'))->listJobs(['queue' => 'q', 'status' => ['failed', 'deadletter'], 'createdAfter' => new DateTimeImmutable('2027-01-01T00:00:00Z')]);

        parse_str($this->history[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame(['status' => 'failed,deadletter', 'created_after' => '2027-01-01T00:00:00.000000Z', 'queue_name' => 'q'], $query);
        $this->assertTrue($list->hasMore);
    }

    #[Test]
    public function an_api_key_list_says_whether_another_page_follows(): void
    {
        $page = '[{"id":"k","rate_limit":60}]';
        foreach ([[['X-Has-More' => 'true'], [], true], [['X-Has-More' => 'false'], ['limit' => 1], false], [[], ['limit' => 1], true], [[], [], false]] as [$headers, $params, $expected]) {
            $list = (new ApiKeysResource($this->http([[200, $page, $headers]])))->list($params);

            $this->assertSame($expected, $list->hasMore);
            $this->assertSame(60, $list->apiKeys[0]->rateLimit);
        }
    }

    #[Test]
    public function a_queue_shows_its_rate_limit(): void
    {
        $queue = (new QueuesResource($this->http([[200, '{"queue_name":"q","rate_limit":20}']])))->get('q');

        $this->assertSame(20, $queue->rateLimit);
        $this->assertSame(20, $queue->toArray()['rateLimit']);
    }

    // --- API keys ---

    #[Test]
    public function a_new_key_is_not_lost_when_the_old_one_cannot_be_deleted(): void
    {
        $http = $this->http([
            [200, '{"id":"old","name":"n","queues":["a"]}'],
            [201, '{"id":"new","key":"sp_live_secret"}'],
            ...array_fill(0, 4, [503, '{"message":"down"}']),
        ]);

        try {
            (new ApiKeysResource($http))->regenerate('old');
            $this->fail('the old key is still active');
        } catch (KeyRotationError $e) {
            $this->assertSame('sp_live_secret', $e->getNewKey()->key);
            $this->assertInstanceOf(ServerError::class, $e->getPrevious());
            foreach ([$e->getMessage(), (string) json_encode($e->toArray()), print_r($e, true)] as $text) {
                $this->assertStringNotContainsString('sp_live_secret', $text);
            }
        }
    }

    // --- Admin ---

    #[Test]
    public function custom_limits_are_sent_under_the_names_the_api_knows(): void
    {
        $admin = new AdminResource($this->http(array_fill(0, 3, [200, '{"id":"o"}'])), 'k');

        $admin->setOrganizationLimits('o', ['maxActiveJobs' => 5, 'max_queues' => 2]);
        $admin->updateOrganization('o', ['planTier' => 'pro', 'customLimits' => ['maxWorkers' => null]]);
        $admin->setOrganizationLimits('o', []);

        $this->assertSame(['custom_limits' => ['max_active_jobs' => 5, 'max_queues' => 2]], $this->body(0));
        $this->assertSame(['plan_tier' => 'pro', 'custom_limits' => ['max_workers' => null]], $this->body(1));
        $this->assertSame('{"custom_limits":{}}', (string) $this->history[2]['request']->getBody());
    }

    #[Test]
    public function the_admin_routes_for_organizations_and_plans(): void
    {
        $http = $this->http([
            [201, '{"organization":{"id":"o","name":"n"},"api_key":{"id":"k","key":"sp_x"}}'],
            [201, '{"id":"k2","key":"sp_y","name":"n"}'],
            [204, ''],
            [200, '[{"tier":"free","max_queues":5}]'],
        ]);
        $admin = new AdminResource($http, 'admin-key');

        $this->assertSame('sp_x', $admin->createOrganization(['name' => 'n', 'slug' => 's', 'planTier' => 'pro'])->apiKey->key);
        $this->assertSame('sp_y', $admin->createApiKey('o', ['name' => 'n'])->key);
        $this->assertTrue($admin->resetUsage('o')->success);
        $this->assertSame([['tier' => 'free', 'maxQueues' => 5]], $admin->listPlans());

        $this->assertSame(
            ['POST /api/v1/admin/organizations', 'POST /api/v1/admin/organizations/o/api-keys', 'POST /api/v1/admin/organizations/o/reset-usage', 'GET /api/v1/admin/plans'],
            $this->sentRoutes(),
        );
        foreach ($this->history as $entry) {
            $this->assertSame('admin-key', $entry['request']->getHeaderLine('X-Admin-Key'));
        }
    }

    // --- Login and billing ---

    #[Test]
    public function login_and_billing_calls_have_all_their_steps(): void
    {
        $http = $this->http([
            [200, '{"message":"sent","email_sent_to":"a***"}'],
            [200, '{"message":"sent","email_sent_to":"a***"}'],
            [200, '{"url":"https://checkout.test/x","session_id":"cs_1"}'],
            [200, '{"status":"code_sent","email_sent_to":"b***"}'],
            [200, '{"status":"verified"}'],
        ]);

        (new AuthResource($http))->emailStart('a@b.test');
        (new AuthResource($http))->emailStart('a@b.test', 'token-1');
        $this->assertSame(['url' => 'https://checkout.test/x', 'sessionId' => 'cs_1'], (new BillingResource($http))->createCheckout(['plan' => 'pro']));
        $this->assertSame(['status' => 'code_sent', 'emailSentTo' => 'b***'], (new OrganizationsResource($http))->startBillingEmailVerification());
        $this->assertSame(['status' => 'verified', 'emailSentTo' => null], (new OrganizationsResource($http))->verifyBillingEmail('123456'));

        $this->assertSame(['email' => 'a@b.test'], $this->body(0));
        $this->assertSame(['email' => 'a@b.test', 'turnstile_token' => 'token-1'], $this->body(1));
        $this->assertSame(['plan' => 'pro'], $this->body(2));
        $this->assertSame(['code' => '123456'], $this->body(4));
    }

    // --- Helpers ---

    /** @param list<array{0: int, 1: string, 2?: array<string, string>}> $answers */
    private function http(array $answers): HttpClient
    {
        return HttpClientFactory::create(
            array_map(static fn (array $answer): Response => new Response($answer[0], $answer[2] ?? [], $answer[1]), $answers),
            $this->history,
        );
    }

    /** @return array<string, mixed> */
    private function body(int $index): array
    {
        return json_decode((string) $this->history[$index]['request']->getBody(), true);
    }

    /** @return list<string> */
    private function sentRoutes(): array
    {
        return array_values(array_map(
            static fn (array $entry): string => $entry['request']->getMethod() . ' ' . $entry['request']->getUri()->getPath(),
            $this->history,
        ));
    }
}
