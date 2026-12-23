<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Store;

use GouveaTech\Scheduler\Contract\ExecutionHistoryInterface;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Execution\ExecutionRecord;

/** Volatile history for one process, keeping at most $retention records per unit. */
final class InMemoryExecutionHistory implements ExecutionHistoryInterface
{
    /** @var array<string, list<ExecutionRecord>> newest last */
    private array $records = [];

    private int $sequence = 0;

    /** @var array<string, list<int>> */
    private array $order = [];

    public function __construct(private readonly int $retention = 100)
    {
        if ($retention < 1 || $retention > 10_000) {
            throw new InvalidScheduleException('History retention is 1 to 10000 records per unit.');
        }
    }

    public function record(ExecutionRecord $record): void
    {
        $this->records[$record->unitKey][] = $record;
        $this->order[$record->unitKey][] = ++$this->sequence;
        if (count($this->records[$record->unitKey]) > $this->retention) {
            $this->records[$record->unitKey] = array_slice($this->records[$record->unitKey], -$this->retention);
            $this->order[$record->unitKey] = array_slice($this->order[$record->unitKey], -$this->retention);
        }
    }

    public function recent(?string $unitKey = null, int $limit = 20): array
    {
        $limit = max(1, min(1_000, $limit));
        $merged = [];
        foreach ($this->records as $key => $records) {
            if ($unitKey !== null && $key !== $unitKey) {
                continue;
            }
            foreach ($records as $index => $record) {
                $merged[$this->order[$key][$index]] = $record;
            }
        }
        krsort($merged);

        return array_slice(array_values($merged), 0, $limit);
    }

    public function sharedAcrossProcesses(): bool
    {
        return false;
    }
}
