<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Core;

use Closure;
use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\Scheduler\Contract\TaskMiddlewareInterface;
use GouveaTech\Scheduler\Execution\TaskContext;

/**
 * Runs each task in its own Core JOB execution scope of a booted application: scoped services created by one task
 * are disposed when it ends, on every exit path, and never reach the next task.
 */
final class CoreScopeMiddleware implements TaskMiddlewareInterface
{
    public function __construct(private readonly Application $application)
    {
    }

    public function process(TaskContext $context, Closure $next): void
    {
        $this->application->run(WorkUnitType::JOB, static function () use ($next): void {
            $next();
        }, 'scheduler:' . $context->taskId);
    }
}
