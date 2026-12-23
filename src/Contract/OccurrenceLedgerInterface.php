<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use DateTimeImmutable;
use GouveaTech\Scheduler\Execution\TaskStatus;

/** Terminal outcomes used to advance overlapping schedules in occurrence order. */
interface OccurrenceLedgerInterface
{
    public function isHandled(string $unitKey, DateTimeImmutable $occurrence): bool;

    /** Idempotently mark one occurrence terminal; false means another process already marked it. */
    public function markHandled(string $unitKey, DateTimeImmutable $occurrence, TaskStatus $status): bool;

    public function pruneHandledThrough(string $unitKey, DateTimeImmutable $occurrence): void;
}
