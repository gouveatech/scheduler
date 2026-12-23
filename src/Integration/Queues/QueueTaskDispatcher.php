<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Queues;

use DateTimeInterface;
use GouveaTech\Queues\Contract\QueueInterface;
use GouveaTech\Queues\Message;
use GouveaTech\Queues\TenantIdentity;
use GouveaTech\Scheduler\Contract\TaskDispatcherInterface;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Execution\TaskResult;
use GouveaTech\Scheduler\Task\TaskAction;
use GouveaTech\Scheduler\Task\TaskTenant;

/**
 * Hands QUEUE tasks to gouveatech/queues. The message carries the task's tenant as a Queues TenantIdentity and the
 * occurrence key as its idempotency key: when a crash makes the scheduler dispatch the same occurrence again, a
 * queue driver that enforces idempotency keys accepts it once and reports the duplicate. The handler's business
 * effects still need their own idempotency: Queues delivers at least once.
 */
final class QueueTaskDispatcher implements TaskDispatcherInterface
{
    public function __construct(private readonly QueueInterface $queue)
    {
    }

    public function dispatch(TaskAction $action, TaskContext $context): TaskResult
    {
        $tenant = $context->tenant;
        $receipt = $this->queue->dispatch(new Message(
            $action->name,
            $action->payload,
            $action->queue,
            $action->priority,
            null,
            [
                'scheduler_task' => $context->taskId,
                'scheduler_occurrence' => $context->occurrence->format(DateTimeInterface::RFC3339),
                'scheduler_manual' => $context->manual,
            ],
            $tenant === null ? null : new TenantIdentity($tenant->type === TaskTenant::INTEGER ? 'integer' : 'text', $tenant->value),
            $context->occurrenceKey(),
        ));

        return TaskResult::dispatched($receipt->messageId, $receipt->duplicate);
    }
}
