<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Task;

use GouveaTech\Scheduler\Contract\TriggerInterface;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;

/**
 * An immutable, validated task definition. A task with tenants runs once per tenant: each (task, tenant) pair is a
 * separate unit with its own state, history and lock.
 */
final class ScheduledTask
{
    /** @var list<TaskTenant> */
    public readonly array $tenants;

    /** @param list<TaskTenant> $tenants */
    public function __construct(
        public readonly string $id,
        public readonly TriggerInterface $trigger,
        public readonly TaskAction $action,
        array $tenants = [],
        public readonly bool $preventOverlap = true,
        public readonly int $lockSeconds = 300,
        public readonly ?MissedRunPolicy $missedRuns = null,
        public readonly bool $enabled = true,
        public readonly string $description = '',
    ) {
        TaskId::assertValid($id);
        if ($lockSeconds < 1 || $lockSeconds > 86_400) {
            throw new InvalidScheduleException('A task lock lasts 1 second to 24 hours.');
        }
        if (strlen($description) > 200 || preg_match('/[\x00-\x1F\x7F]/', $description) === 1) {
            throw new InvalidScheduleException('A task description is at most 200 characters without control characters.');
        }
        if (count($tenants) > 10_000) {
            throw new InvalidScheduleException('A task runs for at most 10000 tenants.');
        }
        $seen = [];
        foreach ($tenants as $tenant) {
            if (isset($seen[$tenant->key()])) {
                throw new InvalidScheduleException('A tenant is listed twice for task ' . $id . '.');
            }
            $seen[$tenant->key()] = true;
        }
        $this->tenants = $tenants;
    }

    public function missedRunPolicy(): MissedRunPolicy
    {
        return $this->missedRuns ?? MissedRunPolicy::skip();
    }

    /** @return non-empty-list<TaskUnit> */
    public function units(): array
    {
        if ($this->tenants === []) {
            return [new TaskUnit($this, null)];
        }

        return array_map(fn (TaskTenant $tenant): TaskUnit => new TaskUnit($this, $tenant), $this->tenants);
    }
}
