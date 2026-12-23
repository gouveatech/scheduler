<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use DateTimeImmutable;
use GouveaTech\Scheduler\Execution\ExecutionRecord;
use GouveaTech\Scheduler\Execution\TaskState;

/**
 * Per-unit scheduler state: the cursor (the last occurrence handled, run or skipped), the pause flag and the last
 * execution. The cursor only moves forward, even when several instances write concurrently.
 */
interface TaskStateStoreInterface
{
    public function get(string $unitKey): ?TaskState;

    /**
     * Move the cursor to $cursor when it is later than the stored one, atomically; never move it back.
     *
     * @return bool true when this call moved the cursor, false when it was already at or past $cursor
     */
    public function advance(string $unitKey, DateTimeImmutable $cursor): bool;

    public function saveLastRun(string $unitKey, ExecutionRecord $record): void;

    public function setPaused(string $unitKey, bool $paused): void;

    /** @return array<string, TaskState> by unit key */
    public function all(): array;

    /** True when other processes see the same state (PDO), false for the in-memory store. */
    public function sharedAcrossProcesses(): bool;
}
