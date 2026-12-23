<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Task;

use GouveaTech\Scheduler\Exception\InvalidScheduleException;

/** The tasks an application declares, by ID, in declaration order. Immutable once built. */
final class TaskRegistry
{
    /** @var array<string, ScheduledTask> */
    private readonly array $tasks;

    /** @param list<ScheduledTask> $tasks */
    public function __construct(array $tasks)
    {
        $byId = [];
        foreach ($tasks as $task) {
            if (isset($byId[$task->id])) {
                throw new InvalidScheduleException('Task ID ' . $task->id . ' is declared twice.');
            }
            $byId[$task->id] = $task;
        }
        if (count($byId) > 1_000) {
            throw new InvalidScheduleException('A registry holds at most 1000 tasks.');
        }
        $this->tasks = $byId;
    }

    /** @return list<ScheduledTask> */
    public function all(): array
    {
        return array_values($this->tasks);
    }

    public function get(string $id): ?ScheduledTask
    {
        return $this->tasks[$id] ?? null;
    }

    public function require(string $id): ScheduledTask
    {
        return $this->tasks[$id] ?? throw new InvalidScheduleException('No task is registered with that ID.');
    }

    /** @return list<TaskUnit> */
    public function units(): array
    {
        $units = [];
        foreach ($this->tasks as $task) {
            foreach ($task->units() as $unit) {
                $units[] = $unit;
            }
        }

        return $units;
    }

    public function unit(string $key): ?TaskUnit
    {
        foreach ($this->units() as $unit) {
            if ($unit->key === $key) {
                return $unit;
            }
        }

        return null;
    }
}
