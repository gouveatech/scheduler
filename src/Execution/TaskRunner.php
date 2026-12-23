<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Execution;

use Closure;
use GouveaTech\Scheduler\Contract\IsolationGuardInterface;
use GouveaTech\Scheduler\Contract\TaskDispatcherInterface;
use GouveaTech\Scheduler\Contract\TaskHandlerResolverInterface;
use GouveaTech\Scheduler\Contract\TaskMiddlewareInterface;
use GouveaTech\Scheduler\Exception\IsolationBreachException;
use GouveaTech\Scheduler\Exception\SchedulerException;
use GouveaTech\Scheduler\Task\TaskAction;
use Throwable;

/**
 * Runs one task action through the middleware chain, then checks the isolation guards. Every exception of the task
 * becomes a FAILED result that keeps only the exception class. A guard that finds a leaked context marks the
 * result as an isolation breach: the scheduler records it and stops (fail closed).
 */
final class TaskRunner
{
    /** @var list<TaskMiddlewareInterface> */
    private readonly array $middlewares;

    /** @var list<IsolationGuardInterface> */
    private readonly array $guards;

    /**
     * @param list<TaskMiddlewareInterface> $middlewares outermost first
     * @param list<IsolationGuardInterface> $guards
     */
    public function __construct(
        private readonly ?TaskHandlerResolverInterface $handlers = null,
        private readonly ?TaskDispatcherInterface $dispatcher = null,
        array $middlewares = [],
        array $guards = [],
    ) {
        $this->middlewares = $middlewares;
        $this->guards = $guards;
    }

    public function run(TaskAction $action, TaskContext $context): TaskResult
    {
        $result = null;
        $core = function () use ($action, $context, &$result): void {
            $result = $this->perform($action, $context);
        };
        $next = $core;
        foreach (array_reverse($this->middlewares) as $middleware) {
            $inner = $next;
            $next = static function () use ($middleware, $context, $inner): void {
                $middleware->process($context, $inner);
            };
        }

        try {
            $next();
            $outcome = $result instanceof TaskResult ? $result : TaskResult::failed(SchedulerException::class);
        } catch (IsolationBreachException $breach) {
            $outcome = TaskResult::failed($breach, true);
        } catch (Throwable $error) {
            $outcome = TaskResult::failed($error);
        }

        foreach ($this->guards as $guard) {
            try {
                $guard->assertClean();
            } catch (Throwable) {
                $outcome = $outcome->withIsolationBreach();
            }
        }

        return $outcome;
    }

    private function perform(TaskAction $action, TaskContext $context): TaskResult
    {
        switch ($action->kind) {
            case TaskAction::CALLBACK:
                $callback = $action->callback ?? throw new SchedulerException('The task callback is missing.');
                $this->call($callback, $context);

                return TaskResult::succeeded();
            case TaskAction::HANDLER:
                if ($this->handlers === null) {
                    throw new SchedulerException('No task handler resolver is configured.');
                }
                $this->handlers->resolve($action->name)->handle($context, $action->payload);

                return TaskResult::succeeded();
            case TaskAction::QUEUE:
                if ($this->dispatcher === null) {
                    throw new SchedulerException('No queue dispatcher is configured.');
                }

                return $this->dispatcher->dispatch($action, $context);
        }

        throw new SchedulerException('Unknown task action.');
    }

    private function call(Closure $callback, TaskContext $context): void
    {
        $callback($context);
    }
}
