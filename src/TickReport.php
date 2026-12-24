<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

use DateTimeImmutable;
use GouveaTech\Scheduler\Execution\ExecutionRecord;
use GouveaTech\Scheduler\Execution\TaskStatus;

/** What one scheduler tick did. */
final class TickReport
{
    /**
     * @param list<ExecutionRecord> $records
     * @param list<string> $ledgerHeld
     */
    public function __construct(
        public readonly DateTimeImmutable $at,
        public readonly array $records,
        /** Due work was left for the next tick (per-tick budget reached, policy maxRuns reached, or stop requested). */
        public readonly bool $deferred = false,
        /** A due occurrence waits for a lock held by another owner. */
        public readonly bool $lockBlocked = false,
        /**
         * Units of allowOverlapping tasks whose due occurrences wait behind an unresolved earlier occurrence: the
         * occurrence ledger limit was reached, the skipped range is capped and blocked, or nothing could run while
         * that occurrence is locked elsewhere and more is due. Nothing was discarded. Another instance briefly
         * holding the same range can make a unit appear here for one tick.
         */
        public readonly array $ledgerHeld = [],
    ) {
    }

    public function count(TaskStatus $status): int
    {
        return count(array_filter($this->records, static fn (ExecutionRecord $record): bool => $record->status === $status));
    }

    /** True when a task failed or a lock backend failed. A lock merely held by another owner is not a failure. */
    public function hasFailures(): bool
    {
        foreach ($this->records as $record) {
            if ($record->status === TaskStatus::FAILED || ($record->status === TaskStatus::LOCK_UNAVAILABLE && $record->errorClass !== null)) {
                return true;
            }
        }

        return false;
    }
}
