<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Execution;

use DateTimeImmutable;

/** Stored state of one unit (task × tenant). */
final class TaskState
{
    public function __construct(
        public readonly string $unitKey,
        /** The last occurrence handled (run or skipped): nothing at or before it is planned again. */
        public readonly ?DateTimeImmutable $cursor,
        public readonly bool $paused = false,
        public readonly ?ExecutionRecord $lastRun = null,
    ) {
    }
}
