<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

use DateTimeImmutable;
use GouveaTech\Scheduler\Execution\ExecutionRecord;
use GouveaTech\Scheduler\Task\TaskUnit;

/** Read-only view of one unit for status displays. */
final class UnitStatus
{
    public function __construct(
        public readonly TaskUnit $unit,
        public readonly bool $paused,
        public readonly ?DateTimeImmutable $cursor,
        public readonly ?ExecutionRecord $lastRun,
        /** The next occurrence not handled yet; it may already be due. Null when the trigger has no more. */
        public readonly ?DateTimeImmutable $nextRun,
    ) {
    }
}
