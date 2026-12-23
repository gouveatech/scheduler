<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

use GouveaTech\Scheduler\Execution\TaskStatus;

/** Totals of a scheduler:work loop. */
final class WorkReport
{
    /** @param array<string, int> $totals by TaskStatus value */
    public function __construct(
        public readonly int $ticks,
        public readonly array $totals,
        public readonly int $storeFailures,
        public readonly string $stopReason,
    ) {
    }

    public function total(TaskStatus $status): int
    {
        return $this->totals[$status->value] ?? 0;
    }
}
