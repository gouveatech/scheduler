<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Execution\TaskResult;
use GouveaTech\Scheduler\Task\TaskAction;

/** Hands a QUEUE task to an asynchronous queue. The Queues integration implements it. */
interface TaskDispatcherInterface
{
    /** @return TaskResult a DISPATCHED result with the message ID (TaskResult::dispatched()) */
    public function dispatch(TaskAction $action, TaskContext $context): TaskResult;
}
