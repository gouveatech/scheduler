<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Store;

use DateTimeImmutable;
use GouveaTech\Scheduler\Contract\TaskStateStoreInterface;
use GouveaTech\Scheduler\Execution\ExecutionRecord;
use GouveaTech\Scheduler\Execution\TaskState;

/**
 * Volatile state for one process: lost when the process ends and invisible to other processes. Fine for tests and
 * for a single scheduler:work process that may forget its cursors on restart (they are rebuilt from the
 * first-run lookback); never a distributed guarantee.
 */
final class InMemoryStateStore implements TaskStateStoreInterface
{
    /** @var array<string, TaskState> */
    private array $states = [];

    public function get(string $unitKey): ?TaskState
    {
        return $this->states[$unitKey] ?? null;
    }

    public function advance(string $unitKey, DateTimeImmutable $cursor): bool
    {
        $state = $this->states[$unitKey] ?? new TaskState($unitKey, null);
        if ($state->cursor !== null && $state->cursor >= $cursor) {
            return false;
        }
        $this->states[$unitKey] = new TaskState($unitKey, $cursor, $state->paused, $state->lastRun);

        return true;
    }

    public function saveLastRun(string $unitKey, ExecutionRecord $record): void
    {
        $state = $this->states[$unitKey] ?? new TaskState($unitKey, null);
        $this->states[$unitKey] = new TaskState($unitKey, $state->cursor, $state->paused, $record);
    }

    public function setPaused(string $unitKey, bool $paused): void
    {
        $state = $this->states[$unitKey] ?? new TaskState($unitKey, null);
        $this->states[$unitKey] = new TaskState($unitKey, $state->cursor, $paused, $state->lastRun);
    }

    public function all(): array
    {
        return $this->states;
    }

    public function sharedAcrossProcesses(): bool
    {
        return false;
    }
}
