<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Unit;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\DisposableInterface;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\Events\EventDispatcher;
use GouveaTech\Events\ListenerRegistry;
use GouveaTech\Logging\Handler\InMemoryHandler;
use GouveaTech\Logging\Logger;
use GouveaTech\Multitenant\InMemoryTenantRegistry;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Queues\Clock\SystemClock as QueueClock;
use GouveaTech\Queues\Contract\JobHandlerInterface;
use GouveaTech\Queues\Dispatcher;
use GouveaTech\Queues\Driver\PdoQueueDriver;
use GouveaTech\Queues\Driver\PdoQueueSchema;
use GouveaTech\Queues\Handler\ContainerHandlerResolver as QueueHandlerResolver;
use GouveaTech\Queues\Handler\HandlerRegistry;
use GouveaTech\Queues\Integration\Multitenant\TenantContextMiddleware as QueueTenantMiddleware;
use GouveaTech\Queues\JobContext;
use GouveaTech\Queues\Middleware\JobMiddlewarePipeline;
use GouveaTech\Queues\ProcessingStatus;
use GouveaTech\Queues\QueueProcessor;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Scheduler\Contract\TaskHandlerInterface;
use GouveaTech\Scheduler\Event\SchedulerEvent;
use GouveaTech\Scheduler\Event\SchedulerEventType;
use GouveaTech\Scheduler\Exception\IsolationBreachException;
use GouveaTech\Scheduler\Exception\TaskHandlerNotFoundException;
use GouveaTech\Scheduler\Exception\TenantUnavailableException;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Execution\TaskRunner;
use GouveaTech\Scheduler\Execution\TaskStatus;
use GouveaTech\Scheduler\Integration\Core\ContainerTaskHandlerResolver;
use GouveaTech\Scheduler\Integration\Core\CoreScopeGuard;
use GouveaTech\Scheduler\Integration\Core\CoreScopeMiddleware;
use GouveaTech\Scheduler\Integration\Events\EventDispatcherObserver;
use GouveaTech\Scheduler\Integration\Logging\LoggerObserver;
use GouveaTech\Scheduler\Integration\Multitenant\TenantContextMiddleware;
use GouveaTech\Scheduler\Integration\Multitenant\TenantScopeGuard;
use GouveaTech\Scheduler\Integration\Queues\QueueTaskDispatcher;
use GouveaTech\Scheduler\Lock\CacheLockProvider;
use GouveaTech\Scheduler\Schedule;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerOptions;
use GouveaTech\Scheduler\Task\TaskTenant;
use GouveaTech\Scheduler\Tests\Support\Harness;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The optional integrations, against the public packages themselves (no test doubles of their behaviour). */
final class IntegrationsTest extends TestCase
{
    private function tenants(): InMemoryTenantRegistry
    {
        return new InMemoryTenantRegistry([
            new Tenant(TenantId::fromInteger(1)),
            new Tenant(TenantId::fromText('acme')),
            new Tenant(TenantId::fromInteger(9), false),
        ]);
    }

    public function testTenantTasksRunInsideTheirValidatedTenantScope(): void
    {
        $scope = new TenantScope();
        $seen = [];
        $h = new Harness();
        $schedule = new Schedule();
        $schedule->call('per-tenant', static function (TaskContext $context) use ($scope, &$seen): void {
            $seen[] = $context->tenant?->key() . '=' . $scope->requireCurrent()->tenantId()->value();
        })->everyMinute()->forTenants(TaskTenant::integer(1), TaskTenant::text('acme'), TaskTenant::integer(9), TaskTenant::integer(404));
        $schedule->call('global', static function () use ($scope, &$seen): void {
            $seen[] = 'global=' . ($scope->current() === null ? 'none' : 'leaked');
        })->everyMinute();
        $runner = new TaskRunner(middlewares: [new TenantContextMiddleware($this->tenants(), $scope)], guards: [new TenantScopeGuard($scope)]);
        $report = $h->scheduler($schedule, $runner)->runDue();

        self::assertSame(['i:1=1', 't:acme=acme', 'global=none'], $seen);
        $byUnit = [];
        foreach ($report->records as $record) {
            $byUnit[$record->unitKey] = $record;
        }
        self::assertSame(TenantUnavailableException::class, $byUnit['per-tenant@i:9']->errorClass, 'inactive tenant: refused before the task runs');
        self::assertSame(TenantUnavailableException::class, $byUnit['per-tenant@i:404']->errorClass, 'unknown tenant: refused before the task runs');
        self::assertNull($scope->current(), 'the previous (empty) context is restored');
    }

    public function testTenantContextIsRestoredAfterAnException(): void
    {
        $scope = new TenantScope();
        $h = new Harness();
        $schedule = new Schedule();
        $schedule->call('boom', static function (): void {
            throw new RuntimeException('synthetic');
        })->everyMinute()->forTenants(TaskTenant::integer(1));
        $runner = new TaskRunner(middlewares: [new TenantContextMiddleware($this->tenants(), $scope)], guards: [new TenantScopeGuard($scope)]);
        $report = $h->scheduler($schedule, $runner)->runDue();
        self::assertSame(RuntimeException::class, $report->records[0]->errorClass);
        self::assertNull($scope->current());
    }

    public function testATenantLeftActiveByEarlierCodeStopsTheScheduler(): void
    {
        $scope = new TenantScope();
        $h = new Harness();
        $ran = false;
        $schedule = new Schedule();
        $schedule->call('global', static function () use (&$ran): void {
            $ran = true;
        })->everyMinute();
        $runner = new TaskRunner(middlewares: [new TenantContextMiddleware($this->tenants(), $scope)], guards: [new TenantScopeGuard($scope)]);
        $scheduler = $h->scheduler($schedule, $runner);
        $tenant = $this->tenants()->findById(TenantId::fromInteger(1));
        self::assertNotNull($tenant);

        $scope->run(new \GouveaTech\Multitenant\TenantContext($tenant), function () use ($scheduler): void {
            try {
                $scheduler->runDue();
                self::fail('A tenant-free task must never inherit an active tenant.');
            } catch (IsolationBreachException) {
                $this->addToAssertionCount(1);
            }
        });
        self::assertFalse($ran);
    }

    public function testTenantsAreIsolatedBetweenFibers(): void
    {
        $scope = new TenantScope();
        $registry = $this->tenants();
        $middleware = new TenantContextMiddleware($registry, $scope);
        $seen = [];
        $fibers = [];
        foreach ([TaskTenant::integer(1), TaskTenant::text('acme')] as $tenant) {
            $fibers[] = new \Fiber(function () use ($middleware, $tenant, $scope, &$seen): void {
                $context = new TaskContext('t', 't@' . $tenant->key(), $tenant, new \DateTimeImmutable(), false, 0, [], 'r', new class () implements \GouveaTech\Scheduler\Contract\TaskLockInterface {
                    public function renew(int $seconds): bool
                    {
                        return true;
                    }

                    public function release(): bool
                    {
                        return true;
                    }
                }, 60, new \GouveaTech\Scheduler\StopToken());
                $middleware->process($context, static function () use ($scope, $tenant, &$seen): void {
                    $before = $scope->requireCurrent()->tenantId()->value();
                    \Fiber::suspend();
                    $seen[] = $tenant->key() . ':' . $before . '->' . $scope->requireCurrent()->tenantId()->value();
                });
            });
        }
        foreach ($fibers as $fiber) {
            $fiber->start();
        }
        foreach ($fibers as $fiber) {
            $fiber->resume();
        }
        self::assertSame(['i:1:1->1', 't:acme:acme->acme'], $seen);
        self::assertNull($scope->current());
    }

    public function testEachTaskRunsInItsOwnCoreScope(): void
    {
        $container = new Container();
        $created = 0;
        $closed = 0;
        $container->factory('scoped.connection', static function () use (&$created, &$closed): DisposableInterface {
            $created++;

            return new class ($closed) implements DisposableInterface {
                public function __construct(private int &$closed)
                {
                }

                public function close(): void
                {
                    $this->closed++;
                }
            };
        }, Lifetime::SCOPED);
        $application = new Application(container: $container);
        $application->boot();

        $h = new Harness();
        $schedule = new Schedule();
        foreach (['a', 'b'] as $id) {
            $schedule->call($id, static function () use ($container): void {
                $container->get('scoped.connection');
                $container->get('scoped.connection');
            })->everyMinute();
        }
        $runner = new TaskRunner(middlewares: [new CoreScopeMiddleware($application)], guards: [new CoreScopeGuard($container)]);
        $report = $h->scheduler($schedule, $runner)->runDue();
        self::assertSame(2, $report->count(TaskStatus::SUCCEEDED));
        self::assertSame(2, $created, 'one scoped instance per task');
        self::assertSame(2, $closed, 'disposed when each task ends');
        self::assertSame(0, $container->activeScopeCount());
        $application->shutdown();
    }

    public function testCoreScopeGuardDetectsAnOpenScope(): void
    {
        $container = new Container();
        $guard = new CoreScopeGuard($container);
        $guard->assertClean();
        $container->runInScope(WorkUnitType::CLI_COMMAND, function () use ($guard, $container): void {
            (new CoreScopeGuard($container, 1))->assertClean();
            try {
                $guard->assertClean();
                self::fail('An open scope must be detected.');
            } catch (IsolationBreachException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    public function testContainerResolverUsesAnExplicitMap(): void
    {
        $container = new Container();
        $handler = new class () implements TaskHandlerInterface {
            public int $calls = 0;

            public function handle(TaskContext $context, array $payload): void
            {
                $this->calls++;
            }
        };
        $container->instance('app.report_handler', $handler);
        $container->instance('app.not_a_handler', new \stdClass());
        $resolver = new ContainerTaskHandlerResolver($container, ['reports.build' => 'app.report_handler', 'reports.bad' => 'app.not_a_handler']);
        self::assertSame($handler, $resolver->resolve('reports.build'));
        foreach (['reports.bad', 'app.report_handler', 'stdClass'] as $name) {
            try {
                $resolver->resolve($name);
                self::fail('Only mapped handler services resolve.');
            } catch (TaskHandlerNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testQueueTasksAreDispatchedToThePublicQueuesPackage(): void
    {
        $pdo = new PDO('sqlite::memory:');
        PdoQueueSchema::install($pdo);
        $driver = new PdoQueueDriver($pdo);
        $received = [];
        $queueScope = new TenantScope();
        $container = new Container();
        $container->instance('job.reports', new class ($received, $queueScope) implements JobHandlerInterface {
            /** @param list<array<string, mixed>> $received */
            public function __construct(private array &$received, private readonly TenantScope $scope)
            {
            }

            public function handle(JobContext $context, array $payload): void
            {
                $this->received[] = ['payload' => $payload, 'tenant' => $context->tenant()?->toArray(), 'task' => $context->metadata()['scheduler_task'] ?? null];
                $this->received[] = ['active' => $this->scope->requireCurrent()->tenantId()->value()];
            }
        });
        $clock = new QueueClock();
        $processor = new QueueProcessor($driver, new QueueHandlerResolver($container, new HandlerRegistry(['reports.build' => 'job.reports'])), new ExponentialRetryPolicy(), new JobMiddlewarePipeline([new QueueTenantMiddleware($queueScope, $this->tenants())]), $clock);
        $queue = new Dispatcher($driver, $processor, $clock);

        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->dispatch('nightly-report', 'reports.build', ['report' => 'synthetic'], 'reports', 4)->everyMinute()->forTenants(TaskTenant::text('acme'));
        $scheduler = $h->scheduler($schedule, new TaskRunner(dispatcher: new QueueTaskDispatcher($queue)));
        $report = $scheduler->runDue();

        $record = $report->records[0];
        self::assertSame(TaskStatus::DISPATCHED, $record->status);
        self::assertNotNull($record->messageId);
        self::assertSame(1, $h->observer->count(SchedulerEventType::TASK_DISPATCHED));

        // The same occurrence dispatched again (a crash before the cursor moved) is a duplicate for the queue.
        $again = (new QueueTaskDispatcher($queue))->dispatch(
            $schedule->registry()->require('nightly-report')->action,
            new TaskContext('nightly-report', 'nightly-report@t:acme', TaskTenant::text('acme'), $record->occurrence, false, 0, ['report' => 'synthetic'], 'r', new class () implements \GouveaTech\Scheduler\Contract\TaskLockInterface {
                public function renew(int $seconds): bool
                {
                    return true;
                }

                public function release(): bool
                {
                    return true;
                }
            }, 60, new \GouveaTech\Scheduler\StopToken()),
        );
        self::assertTrue($again->duplicate);
        self::assertSame($record->messageId, $again->messageId);

        $result = $queue->processNext('reports');
        self::assertNotNull($result);
        self::assertSame(ProcessingStatus::COMPLETED, $result->status, (string) $result->failureType);
        self::assertNull($queue->processNext('reports'), 'delivered once');
        self::assertSame([
            ['payload' => ['report' => 'synthetic'], 'tenant' => ['type' => 'text', 'value' => 'acme'], 'task' => 'nightly-report'],
            ['active' => 'acme'],
        ], $received, 'the queue worker runs the job inside the same tenant');
    }

    public function testLoggerObserverLogsStructuredSafeContext(): void
    {
        $memory = new InMemoryHandler();
        $logger = new Logger('scheduler', [$memory]);
        $h = new Harness();
        $schedule = new Schedule();
        $schedule->handler('secretive', 'reports.missing', ['api_key' => 'synthetic-key-999'])->everyMinute();
        $schedule->call('fails', static function (): void {
            throw new RuntimeException('token=synthetic-token-123');
        })->everyMinute();
        $scheduler = new Scheduler($schedule->registry(), $h->state, $h->history, new CacheLockProvider($h->locks), new TaskRunner(), $h->clock, new SchedulerOptions('r'), [new LoggerObserver($logger)]);
        $scheduler->runDue();

        $records = $memory->records();
        self::assertNotEmpty($records);
        $levels = array_map(static fn ($r): string => $r->level->name, $records);
        self::assertContains('Error', $levels);
        foreach ($records as $record) {
            $dump = (string) json_encode([$record->message, $record->context]);
            self::assertStringNotContainsString('synthetic-key-999', $dump);
            self::assertStringNotContainsString('synthetic-token-123', $dump);
            self::assertArrayHasKey('event', $record->context);
        }
    }

    public function testEventsAreDispatchedThroughPsr14(): void
    {
        $listeners = new ListenerRegistry();
        $seen = [];
        $listeners->addListener(SchedulerEvent::class, static function (SchedulerEvent $event) use (&$seen): void {
            $seen[] = $event->type->value;
        });
        $h = new Harness();
        $schedule = new Schedule();
        $schedule->call('m', static function (): void {
        })->everyMinute();
        $scheduler = new Scheduler($schedule->registry(), $h->state, $h->history, new CacheLockProvider($h->locks), new TaskRunner(), $h->clock, new SchedulerOptions('r'), [new EventDispatcherObserver(new EventDispatcher($listeners))]);
        $scheduler->runDue();
        self::assertSame(['scheduler.task.started', 'scheduler.task.completed'], $seen);
    }
}
