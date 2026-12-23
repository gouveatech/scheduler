<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use GouveaTech\Scheduler\Execution\ExecutionRecord;

/** Bounded execution history: implementations keep at most a fixed number of records per unit. */
interface ExecutionHistoryInterface
{
    public function record(ExecutionRecord $record): void;

    /** @return list<ExecutionRecord> newest first; all units when $unitKey is null */
    public function recent(?string $unitKey = null, int $limit = 20): array;

    public function sharedAcrossProcesses(): bool;
}
