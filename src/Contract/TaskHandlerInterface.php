<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use GouveaTech\Scheduler\Execution\TaskContext;

/** Application code run by a HANDLER task. Throw to report failure; the message of the exception is never stored. */
interface TaskHandlerInterface
{
    /** @param array<array-key, mixed> $payload the JSON-compatible payload declared with the task */
    public function handle(TaskContext $context, array $payload): void;
}
