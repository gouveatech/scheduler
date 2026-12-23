<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Task;

/** One task for one tenant (or for no tenant): the unit that has state, history and a lock. */
final class TaskUnit
{
    public readonly string $key;

    public function __construct(public readonly ScheduledTask $task, public readonly ?TaskTenant $tenant)
    {
        $this->key = $tenant === null ? $task->id : $task->id . '@' . $tenant->key();
    }
}
