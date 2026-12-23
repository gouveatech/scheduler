<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Support;

use GouveaTech\Cache\Lock\ArrayLockBackend;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Scheduler\Clock\ManualClock;
use GouveaTech\Scheduler\Contract\ExecutionHistoryInterface;
use GouveaTech\Scheduler\Contract\TaskStateStoreInterface;
use GouveaTech\Scheduler\Execution\TaskRunner;
use GouveaTech\Scheduler\Lock\CacheLockProvider;
use GouveaTech\Scheduler\Schedule;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerOptions;
use GouveaTech\Scheduler\Store\InMemoryExecutionHistory;
use GouveaTech\Scheduler\Store\InMemoryStateStore;

/** Builds schedulers over real in-process backends: in-memory stores, gouveatech/cache array locks, a manual clock. */
final class Harness
{
    public readonly ManualClock $clock;

    public readonly LockManager $locks;

    public readonly TaskStateStoreInterface $state;

    public readonly ExecutionHistoryInterface $history;

    public readonly RecordingObserver $observer;

    public function __construct(
        string $now = '2026-03-01T12:00:30Z',
        ?TaskStateStoreInterface $state = null,
        ?ExecutionHistoryInterface $history = null,
        ?LockManager $locks = null,
    ) {
        $this->clock = new ManualClock($now);
        $this->locks = $locks ?? new LockManager(new ArrayLockBackend());
        $this->state = $state ?? new InMemoryStateStore();
        $this->history = $history ?? new InMemoryExecutionHistory();
        $this->observer = new RecordingObserver();
    }

    public function scheduler(Schedule $schedule, ?TaskRunner $runner = null, ?SchedulerOptions $options = null): Scheduler
    {
        return new Scheduler(
            $schedule->registry(),
            $this->state,
            $this->history,
            new CacheLockProvider($this->locks),
            $runner ?? new TaskRunner(),
            $this->clock,
            $options ?? new SchedulerOptions('test-runner'),
            [$this->observer],
        );
    }

    /** A lock manager whose lease clock the test controls, to make leases expire during a task. */
    public static function lockManagerWithClock(CacheClock $clock): LockManager
    {
        return new LockManager(new ArrayLockBackend(), $clock);
    }
}
