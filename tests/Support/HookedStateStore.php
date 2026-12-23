<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Support;

use Closure;
use DateTimeImmutable;
use GouveaTech\Scheduler\Contract\TaskStateStoreInterface;
use GouveaTech\Scheduler\Execution\ExecutionRecord;
use GouveaTech\Scheduler\Execution\TaskState;
use GouveaTech\Scheduler\Store\InMemoryStateStore;

/**
 * A real in-memory store with hooks around reads and cursor moves, to inject a failure or another instance's write
 * at an exact point of a tick.
 */
final class HookedStateStore implements TaskStateStoreInterface
{
    public int $reads = 0;

    /** @var (Closure(int $read, string $unitKey, self $store): void)|null */
    public ?Closure $beforeGet = null;

    /** @var (Closure(string $unitKey): void)|null */
    public ?Closure $beforeAdvance = null;

    public function __construct(public readonly TaskStateStoreInterface $inner = new InMemoryStateStore())
    {
    }

    public function get(string $unitKey): ?TaskState
    {
        $this->reads++;
        if ($this->beforeGet !== null) {
            ($this->beforeGet)($this->reads, $unitKey, $this);
        }

        return $this->inner->get($unitKey);
    }

    public function advance(string $unitKey, DateTimeImmutable $cursor): bool
    {
        if ($this->beforeAdvance !== null) {
            ($this->beforeAdvance)($unitKey);
        }

        return $this->inner->advance($unitKey, $cursor);
    }

    public function saveLastRun(string $unitKey, ExecutionRecord $record): void
    {
        $this->inner->saveLastRun($unitKey, $record);
    }

    public function setPaused(string $unitKey, bool $paused): void
    {
        $this->inner->setPaused($unitKey, $paused);
    }

    public function all(): array
    {
        return $this->inner->all();
    }

    public function sharedAcrossProcesses(): bool
    {
        return $this->inner->sharedAcrossProcesses();
    }
}
