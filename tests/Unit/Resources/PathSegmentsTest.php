<?php

declare(strict_types=1);

namespace Spooled\Tests\Unit\Resources;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Spooled\Errors\ValidationError;
use Spooled\Resources\AdminResource;
use Spooled\Resources\ApiKeysResource;
use Spooled\Resources\JobsResource;
use Spooled\Resources\OrganizationsResource;
use Spooled\Resources\QueuesResource;
use Spooled\Resources\SchedulesResource;
use Spooled\Resources\WebhookIngestionResource;
use Spooled\Resources\WebhooksResource;
use Spooled\Resources\WorkersResource;
use Spooled\Resources\WorkflowJobsSubResource;
use Spooled\Resources\WorkflowsResource;
use Spooled\Tests\Support\HttpClientFactory;
use Spooled\Util\PathSegment;
use Throwable;

/**
 * An id or a name stays one segment of the request path, whatever it contains.
 */
#[CoversClass(PathSegment::class)]
final class PathSegmentsTest extends TestCase
{
    /** Reaches `DELETE /api-keys/K1?delete_jobs=true` when it is put into a path as it is. */
    private const HOSTILE = '../api-keys/K1?delete_jobs=true#';

    /** @return array<string, array{class-string, string, list<mixed>, string}> */
    public static function calls(): array
    {
        $calls = [
            [JobsResource::class, 'get', ['ID'], 'jobs/ID'],
            [JobsResource::class, 'history', ['ID'], 'jobs/ID/history'],
            [JobsResource::class, 'cancel', ['ID'], 'jobs/ID'],
            [JobsResource::class, 'retry', ['ID'], 'jobs/ID/retry'],
            [JobsResource::class, 'boostPriority', ['ID', 5], 'jobs/ID/priority'],
            [JobsResource::class, 'complete', ['ID', []], 'jobs/ID/complete'],
            [JobsResource::class, 'fail', ['ID', []], 'jobs/ID/fail'],
            [JobsResource::class, 'heartbeat', ['ID', []], 'jobs/ID/heartbeat'],
            [WorkersResource::class, 'get', ['ID'], 'workers/ID'],
            [WorkersResource::class, 'heartbeat', ['ID'], 'workers/ID/heartbeat'],
            [WorkersResource::class, 'deregister', ['ID'], 'workers/ID/deregister'],
            [SchedulesResource::class, 'get', ['ID'], 'schedules/ID'],
            [SchedulesResource::class, 'update', ['ID', []], 'schedules/ID'],
            [SchedulesResource::class, 'delete', ['ID'], 'schedules/ID'],
            [SchedulesResource::class, 'pause', ['ID'], 'schedules/ID/pause'],
            [SchedulesResource::class, 'resume', ['ID'], 'schedules/ID/resume'],
            [SchedulesResource::class, 'trigger', ['ID'], 'schedules/ID/trigger'],
            [SchedulesResource::class, 'history', ['ID'], 'schedules/ID/history'],
            [WorkflowsResource::class, 'get', ['ID'], 'workflows/ID'],
            [WorkflowsResource::class, 'cancel', ['ID'], 'workflows/ID/cancel'],
            [WorkflowsResource::class, 'retry', ['ID'], 'workflows/ID/retry'],
            [WorkflowsResource::class, 'delete', ['ID'], 'workflows/ID/cancel'],
            [WorkflowJobsSubResource::class, 'list', ['ID'], 'workflows/ID'],
            [WorkflowJobsSubResource::class, 'getStatus', ['ID'], 'workflows/ID'],
            [WorkflowJobsSubResource::class, 'getDependencies', ['ID'], 'jobs/ID/dependencies'],
            [WorkflowJobsSubResource::class, 'addDependencies', ['ID', []], 'jobs/ID/dependencies'],
            [WebhooksResource::class, 'get', ['ID'], 'outgoing-webhooks/ID'],
            [WebhooksResource::class, 'update', ['ID', []], 'outgoing-webhooks/ID'],
            [WebhooksResource::class, 'enable', ['ID'], 'outgoing-webhooks/ID'],
            [WebhooksResource::class, 'disable', ['ID'], 'outgoing-webhooks/ID'],
            [WebhooksResource::class, 'delete', ['ID'], 'outgoing-webhooks/ID'],
            [WebhooksResource::class, 'test', ['ID'], 'outgoing-webhooks/ID/test'],
            [WebhooksResource::class, 'getDeliveries', ['ID'], 'outgoing-webhooks/ID/deliveries'],
            [WebhooksResource::class, 'retryDelivery', ['ID', 'd'], 'outgoing-webhooks/ID/retry/d'],
            [WebhooksResource::class, 'retryDelivery', ['w', 'ID'], 'outgoing-webhooks/w/retry/ID'],
            [ApiKeysResource::class, 'get', ['ID'], 'api-keys/ID'],
            [ApiKeysResource::class, 'update', ['ID', []], 'api-keys/ID'],
            [ApiKeysResource::class, 'delete', ['ID'], 'api-keys/ID'],
            [ApiKeysResource::class, 'revoke', ['ID'], 'api-keys/ID'],
            [ApiKeysResource::class, 'regenerate', ['ID'], 'api-keys/ID'],
            [OrganizationsResource::class, 'get', ['ID'], 'organizations/ID'],
            [OrganizationsResource::class, 'update', ['ID', []], 'organizations/ID'],
            [OrganizationsResource::class, 'delete', ['ID'], 'organizations/ID'],
            [OrganizationsResource::class, 'getMembers', ['ID'], 'organizations/ID/members'],
            [OrganizationsResource::class, 'removeMember', ['o', 'ID'], 'api-keys/ID'],
            [WebhookIngestionResource::class, 'custom', ['ID', []], 'webhooks/ID/custom'],
            [AdminResource::class, 'getOrganization', ['ID'], 'admin/organizations/ID'],
            [AdminResource::class, 'updateOrganization', ['ID', []], 'admin/organizations/ID'],
            [AdminResource::class, 'setOrganizationLimits', ['ID', []], 'admin/organizations/ID'],
            [AdminResource::class, 'deleteOrganization', ['ID'], 'admin/organizations/ID'],
            [AdminResource::class, 'getJob', ['ID'], 'jobs/ID'],
            [AdminResource::class, 'cancelJob', ['ID'], 'jobs/ID'],
            [AdminResource::class, 'getWorker', ['ID'], 'workers/ID'],
            [AdminResource::class, 'deregisterWorker', ['ID'], 'workers/ID/deregister'],
        ];

        $named = [];
        foreach ($calls as $call) {
            $named[(new ReflectionClass($call[0]))->getShortName() . '::' . $call[1] . ' ' . $call[3]] = $call;
        }

        return $named;
    }

    /** @return array<string, array{class-string, string, list<mixed>, string}> */
    public static function queueCalls(): array
    {
        $calls = [
            [QueuesResource::class, 'get', ['NAME'], 'queues/NAME'],
            [QueuesResource::class, 'updateConfig', ['NAME', []], 'queues/NAME/config'],
            [QueuesResource::class, 'getStats', ['NAME'], 'queues/NAME/stats'],
            [QueuesResource::class, 'pause', ['NAME'], 'queues/NAME/pause'],
            [QueuesResource::class, 'resume', ['NAME'], 'queues/NAME/resume'],
            [QueuesResource::class, 'delete', ['NAME'], 'queues/NAME'],
            [QueuesResource::class, 'purge', ['NAME'], 'queues/NAME'],
            [AdminResource::class, 'purgeQueue', ['NAME'], 'queues/NAME'],
        ];

        $named = [];
        foreach ($calls as $call) {
            $named[(new ReflectionClass($call[0]))->getShortName() . '::' . $call[1]] = $call;
        }

        return $named;
    }

    /** @param list<mixed> $arguments */
    #[Test]
    #[DataProvider('calls')]
    public function anIdThatCouldNameAnotherRouteIsRefusedBeforeARequestLeaves(string $class, string $method, array $arguments, string $path): void
    {
        foreach (['', '.', '..', '../queues/orders', 'a/b', 'a\\b', 'x?delete_jobs=true', 'x#', '%2e%2e', 'a%2Fb', "a\nb", "a\0b", "a\x7Fb"] as $id) {
            $sent = $this->call($class, $method, $this->withValue($arguments, 'ID', $id), $error);

            $this->assertSame([], $sent, 'a request left for the id ' . json_encode($id));
            $this->assertInstanceOf(ValidationError::class, $error);
            $this->assertSame('INVALID_PATH_PARAMETER', $error->errorCode);
            if (strlen($id) > 2) {
                $this->assertStringNotContainsString($id, $error->getMessage());
            }
        }
    }

    /** @param list<mixed> $arguments */
    #[Test]
    #[DataProvider('calls')]
    public function anOrdinaryIdReachesItsRoute(string $class, string $method, array $arguments, string $path): void
    {
        foreach (['0193-ab_C.d', 'a b:ü@x;y=1&z+,'] as $id) {
            $sent = $this->call($class, $method, $this->withValue($arguments, 'ID', $id));

            $this->assertNotSame([], $sent);
            $this->assertSame(
                '/api/v1/' . str_replace('ID', rawurlencode($id), $path),
                $sent[0]->getUri()->getPath(),
            );
            $this->assertSame('', $sent[0]->getUri()->getFragment());
        }
    }

    /** @param list<mixed> $arguments */
    #[Test]
    #[DataProvider('queueCalls')]
    public function aQueueNameIsEscapedNotRefused(string $class, string $method, array $arguments, string $path): void
    {
        foreach (['emails', 'träge.queue-1_x', 'a/b', '../api-keys/K1', 'orders?delete_jobs=true', 'x#y', '50%', '%2e%2e'] as $name) {
            $sent = $this->call($class, $method, $this->withValue($arguments, 'NAME', $name));

            $this->assertNotSame([], $sent, 'nothing was sent for ' . $name);
            $this->assertSame(
                '/api/v1/' . str_replace('NAME', rawurlencode($name), $path),
                $sent[0]->getUri()->getPath(),
            );
        }

        foreach (['', '.', '..'] as $name) {
            $this->assertSame([], $this->call($class, $method, $this->withValue($arguments, 'NAME', $name), $error));
            $this->assertInstanceOf(ValidationError::class, $error);
        }
    }

    /**
     * Calls every public method of every resource with a hostile string in each
     * string argument, so a method added later without the helper fails here.
     */
    #[Test]
    public function noMethodLetsAStringArgumentChooseTheRoute(): void
    {
        $called = 0;
        foreach (glob(dirname(__DIR__, 3) . '/src/Resources/*.php') ?: [] as $file) {
            require_once $file;
        }

        foreach (get_declared_classes() as $class) {
            if (!str_starts_with($class, 'Spooled\\Resources\\') || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isConstructor() || $method->isStatic()) {
                    continue;
                }
                $arguments = [];
                foreach ($method->getParameters() as $parameter) {
                    $type = $parameter->getType();
                    $arguments[] = match ($type instanceof ReflectionNamedType ? $type->getName() : 'mixed') {
                        'string' => self::HOSTILE,
                        'array' => [],
                        'int' => 1,
                        'bool' => false,
                        default => null,
                    };
                }
                $called++;
                foreach ($this->call($class, $method->getName(), $arguments) as $request) {
                    $where = "{$class}::{$method->getName()} sent {$request->getMethod()} {$request->getUri()}";
                    $this->assertStringNotContainsString('/K1', $request->getUri()->getPath(), $where);
                    parse_str($request->getUri()->getQuery(), $query);
                    if (!in_array($method->getName(), ['purge', 'purgeQueue'], true)) {
                        $this->assertArrayNotHasKey('delete_jobs', $query, $where);
                    }
                }
            }
        }

        $this->assertGreaterThan(80, $called);
    }

    /**
     * @param class-string $class
     * @param list<mixed> $arguments
     * @return list<RequestInterface> The requests that left
     */
    private function call(string $class, string $method, array $arguments, ?Throwable &$error = null): array
    {
        $error = null;
        $history = [];
        $http = HttpClientFactory::create(array_fill(0, 4, new Response(200, [], '{"id":"x","name":"n"}')), $history);

        try {
            (new $class($http))->{$method}(...$arguments);
        } catch (Throwable $e) {
            $error = $e;
        }

        return array_values(array_map(static fn (array $entry): RequestInterface => $entry['request'], $history));
    }

    /**
     * @param list<mixed> $arguments
     * @return list<mixed>
     */
    private function withValue(array $arguments, string $placeholder, string $value): array
    {
        return array_map(static fn (mixed $argument): mixed => $argument === $placeholder ? $value : $argument, $arguments);
    }
}
