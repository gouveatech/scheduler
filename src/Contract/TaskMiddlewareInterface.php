<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use Closure;
use GouveaTech\Scheduler\Execution\TaskContext;

/** Wraps the execution of a task, for example in a Core scope or a tenant scope. Must call $next exactly once. */
interface TaskMiddlewareInterface
{
    /** @param Closure(): void $next */
    public function process(TaskContext $context, Closure $next): void;
}
