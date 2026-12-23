<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

use DateTimeImmutable;
use GouveaTech\Scheduler\Clock\SystemClock;
use GouveaTech\Scheduler\Contract\ClockInterface;
use GouveaTech\Scheduler\Contract\ExecutionHistoryInterface;
use GouveaTech\Scheduler\Contract\SchedulerObserverInterface;
use GouveaTech\Scheduler\Contract\SleeperInterface;
use GouveaTech\Scheduler\Contract\TaskLockInterface;
use GouveaTech\Scheduler\Contract\TaskLockProviderInterface;
use GouveaTech\Scheduler\Contract\TaskStateStoreInterface;
use GouveaTech\Scheduler\Event\ObserverList;
use GouveaTech\Scheduler\Event\SchedulerEvent;
use GouveaTech\Scheduler\Event\SchedulerEventType;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Exception\IsolationBreachException;
use GouveaTech\Scheduler\Exception\StoreException;
use GouveaTech\Scheduler\Execution\ExecutionRecord;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Execution\TaskRunner;
use GouveaTech\Scheduler\Execution\TaskStatus;
use GouveaTech\Scheduler\Internal\Micro;
use GouveaTech\Scheduler\Internal\OccurrencePlanner;
use GouveaTech\Scheduler\Runtime\SystemSleeper;
use GouveaTech\Scheduler\Task\TaskAction;
use GouveaTech\Scheduler\Task\TaskRegistry;
use GouveaTech\Scheduler\Task\TaskTenant;
use GouveaTech\Scheduler\Task\TaskUnit;
use Throwable;

/**
 * Runs the tasks of a registry when they are due.
 *
 * For every unit (task × tenant) the state store keeps a cursor: the last occurrence handled. A tick plans the
 * occurrences in (cursor, now] under the task's missed-run policy, then, for each one to run: takes the unit lock
 * (or the occurrence lock when overlapping is allowed), re-reads the state under the lock, runs the task, and only
 * then moves the cursor. The guarantee is at-least-once per planned occurrence within the policy, with overlap
 * prevention, not exactly-once: a process that dies after running a task and before moving the cursor makes the
 * occurrence run again once its lock expires, if the policy still allows it.
 */
final class Scheduler
{
    private readonly ObserverList $observers;

    private readonly OccurrencePlanner $planner;

    /** @var array<string, int> unit key => occurrence (µs) whose held lock was already recorded by this process */
    private array $lockNoticed = [];

    /** @var array<string, true> units whose backward clock was already reported by this process */
    private array $clockNoticed = [];

    /** @param list<SchedulerObserverInterface> $observers */
    public function __construct(
        private readonly TaskRegistry $registry,
        private readonly TaskStateStoreInterface $state,
        private readonly ExecutionHistoryInterface $history,
        private readonly TaskLockProviderInterface $locks,
        private readonly TaskRunner $runner = new TaskRunner(),
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly SchedulerOptions $options = new SchedulerOptions(),
        array $observers = [],
    ) {
        $this->observers = new ObserverList($observers);
        $this->planner = new OccurrencePlanner($options->firstRunLookbackSeconds, $options->skippedCountCap);
    }

    public function registry(): TaskRegistry
    {
        return $this->registry;
    }

    public function options(): SchedulerOptions
    {
        return $this->options;
    }

    /**
     * What each backend guarantees, for status displays: in-memory state or locks are never a distributed guarantee.
     *
     * @return array{state_shared: bool, history_shared: bool, locks_across_processes: bool, locks_across_hosts: bool}
     */
    public function guarantees(): array
    {
        return [
            'state_shared' => $this->state->sharedAcrossProcesses(),
            'history_shared' => $this->history->sharedAcrossProcesses(),
            'locks_across_processes' => $this->locks->sharedAcrossProcesses(),
            'locks_across_hosts' => $this->locks->sharedAcrossHosts(),
        ];
    }

    /**
     * Run every due occurrence once (scheduler:run, called by cron every minute).
     *
     * @throws StoreException when the state store fails: nothing is guessed without state
     * @throws IsolationBreachException after recording the breach: the process must not run anything else
     *
     * @phpstan-impure
     */
    public function runDue(?StopToken $token = null): TickReport
    {
        $token ??= new StopToken();
        $now = $this->clock->now();
        $records = [];
        $budget = $this->options->maxRunsPerTick;
        $deferred = false;
        $lockBlocked = false;

        foreach ($this->registry->units() as $unit) {
            if (!$unit->task->enabled) {
                continue;
            }
            if ($token->isRequested() || $budget <= 0) {
                $deferred = true;
                break;
            }
            $state = $this->state->get($unit->key);
            if ($state !== null && $state->paused) {
                continue;
            }
            $cursor = $state?->cursor;
            if ($cursor === null) {
                // First sight of this unit (new task, tenant or store): start from a short lookback, and persist it so
                // the missed-run policy applies from here on, even if nothing is due yet.
                $cursor = Micro::addSeconds($now, -$this->options->firstRunLookbackSeconds);
                if (!$this->state->advance($unit->key, $cursor)) {
                    $cursor = $this->state->get($unit->key)->cursor ?? $cursor;
                }
            }
            $plan = $this->planner->plan($unit->task->trigger, $unit->task->missedRunPolicy(), $cursor, $now);
            if ($plan->clockBehind) {
                if (!isset($this->clockNoticed[$unit->key])) {
                    $this->clockNoticed[$unit->key] = true;
                    $this->emit(new SchedulerEvent(SchedulerEventType::CLOCK_BEHIND, $now, $this->options->runnerId, $unit->key, $unit->task->id, $unit->tenant?->key(), $state?->cursor));
                }
                continue;
            }
            unset($this->clockNoticed[$unit->key]);
            $deferred = $deferred || $plan->morePending;

            if ($plan->skippedUntil !== null && $plan->skippedFrom !== null && $this->state->advance($unit->key, $plan->skippedUntil)) {
                $record = new ExecutionRecord(
                    $unit->key,
                    $unit->task->id,
                    $unit->tenant?->key(),
                    TaskStatus::SKIPPED,
                    $plan->skippedUntil,
                    $now,
                    $now,
                    $this->options->runnerId,
                    skippedCount: $plan->skippedCount,
                    skippedCountCapped: $plan->skippedCapped,
                    skippedFrom: $plan->skippedFrom,
                );
                $this->history->record($record);
                $records[] = $record;
                $this->emit(SchedulerEvent::fromRecord(SchedulerEventType::TASK_SKIPPED, $record, $now));
            }

            foreach ($plan->run as $occurrence) {
                if ($token->isRequested() || $budget <= 0) {
                    $deferred = true;
                    break;
                }
                [$outcome, $record] = $this->execute($unit, $occurrence, false, $token);
                if ($record !== null) {
                    $records[] = $record;
                }
                if ($outcome === 'lock') {
                    $lockBlocked = true;
                    if ($unit->task->preventOverlap) {
                        break; // later occurrences of this unit wait behind the running one
                    }
                    continue;
                }
                if ($outcome === 'ran') {
                    $budget--;
                }
                if ($outcome === 'paused') {
                    break;
                }
            }
        }

        return new TickReport($now, $records, $deferred, $lockBlocked);
    }

    /**
     * Run a task now, outside its schedule (scheduler:run --task). The cursor does not move, so the planned
     * occurrences are unaffected. The overlap lock still applies: a task already running elsewhere is not started.
     *
     * @throws InvalidScheduleException for an unknown task, or a tenant the task does not run for
     * @throws StoreException when the state store fails
     * @throws IsolationBreachException
     */
    public function runNow(string $taskId, ?TaskTenant $tenant = null): ExecutionRecord
    {
        $unit = $this->unitFor($taskId, $tenant);
        [, $record] = $this->execute($unit, $this->clock->now(), true, new StopToken(), true);
        if ($record === null) {
            throw new \LogicException('A manual run always produces a record.');
        }

        return $record;
    }

    /**
     * The persistent loop (scheduler:work): tick, then sleep until the next occurrence or at most maxIdleSeconds,
     * until the stop token is requested. A failing store is retried with exponential backoff up to 60 s; an
     * isolation breach ends the loop with an exception.
     */
    public function work(StopToken $token, ?SleeperInterface $sleeper = null, ?int $maxTicks = null): WorkReport
    {
        if ($maxTicks !== null && $maxTicks < 1) {
            throw new InvalidScheduleException('The tick limit must be positive.');
        }
        $sleeper ??= new SystemSleeper();
        $ticks = 0;
        $storeFailures = 0;
        $consecutiveStoreFailures = 0;
        $totals = [];
        $reason = 'stop_requested';
        $this->emit(new SchedulerEvent(SchedulerEventType::SCHEDULER_STARTED, $this->clock->now(), $this->options->runnerId));
        try {
            while (!$token->isRequested()) {
                try {
                    $report = $this->runDue($token);
                    $consecutiveStoreFailures = 0;
                    foreach ($report->records as $record) {
                        $totals[$record->status->value] = ($totals[$record->status->value] ?? 0) + 1;
                    }
                    $wait = $this->waitMilliseconds($report);
                } catch (StoreException $error) {
                    $storeFailures++;
                    $consecutiveStoreFailures++;
                    $this->emit(new SchedulerEvent(SchedulerEventType::STORE_UNAVAILABLE, $this->clock->now(), $this->options->runnerId, errorClass: $error::class, count: $consecutiveStoreFailures));
                    $wait = 1_000 * min(60, 2 ** min(6, $consecutiveStoreFailures - 1));
                }
                $ticks++;
                if ($maxTicks !== null && $ticks >= $maxTicks) {
                    $reason = 'max_ticks';
                    break;
                }
                if ($token->isRequested()) {
                    break;
                }
                $sleeper->sleep($wait, $token);
            }
            if ($token->isRequested()) {
                $reason = $token->reason() ?? 'stop_requested';
            }
        } catch (IsolationBreachException $breach) {
            $reason = 'isolation_breach';
            throw $breach;
        } finally {
            $this->emit(new SchedulerEvent(SchedulerEventType::SCHEDULER_STOPPED, $this->clock->now(), $this->options->runnerId, count: $ticks, reason: $reason));
        }

        return new WorkReport($ticks, $totals, $storeFailures, $reason);
    }

    /**
     * Occurrences the next tick would run, as seen now, without running anything or moving any cursor.
     *
     * @return list<DueOccurrence>
     */
    public function due(): array
    {
        $now = $this->clock->now();
        $due = [];
        foreach ($this->registry->units() as $unit) {
            if (!$unit->task->enabled) {
                continue;
            }
            $state = $this->state->get($unit->key);
            if ($state !== null && $state->paused) {
                continue;
            }
            $plan = $this->planner->plan($unit->task->trigger, $unit->task->missedRunPolicy(), $state?->cursor, $now);
            foreach ($plan->run as $occurrence) {
                $due[] = new DueOccurrence($unit, $occurrence);
            }
        }

        return $due;
    }

    /**
     * The next $count occurrences of a task after $from (default: now), in the task's time zone.
     *
     * @return list<DateTimeImmutable>
     */
    public function nextRuns(string $taskId, int $count = 5, ?DateTimeImmutable $from = null): array
    {
        if ($count < 1 || $count > 100) {
            throw new InvalidScheduleException('Between 1 and 100 occurrences can be listed.');
        }
        $trigger = $this->registry->require($taskId)->trigger;
        $cursor = $from ?? $this->clock->now();
        $runs = [];
        while (count($runs) < $count && ($cursor = $trigger->nextAfter($cursor)) !== null) {
            $runs[] = $cursor;
        }

        return $runs;
    }

    /** @return list<UnitStatus> */
    public function status(): array
    {
        $now = $this->clock->now();
        $states = $this->state->all();
        $statuses = [];
        foreach ($this->registry->units() as $unit) {
            $state = $states[$unit->key] ?? null;
            $cursor = $state?->cursor;
            $next = $unit->task->enabled ? $unit->task->trigger->nextAfter($cursor ?? Micro::addSeconds($now, -$this->options->firstRunLookbackSeconds)) : null;
            $statuses[] = new UnitStatus($unit, $state !== null && $state->paused, $cursor, $state?->lastRun, $next);
        }

        return $statuses;
    }

    /** Pause a task (every tenant, or one). A paused unit is not planned; its missed occurrences follow the policy on resume. */
    public function pause(string $taskId, ?TaskTenant $tenant = null): int
    {
        return $this->setPaused($taskId, $tenant, true);
    }

    public function resume(string $taskId, ?TaskTenant $tenant = null): int
    {
        return $this->setPaused($taskId, $tenant, false);
    }

    /** @return list<ExecutionRecord> */
    public function history(?string $unitKey = null, int $limit = 20): array
    {
        return $this->history->recent($unitKey, $limit);
    }

    public function observerFailures(): int
    {
        return $this->observers->failures();
    }

    private function setPaused(string $taskId, ?TaskTenant $tenant, bool $paused): int
    {
        $units = $tenant === null ? $this->registry->require($taskId)->units() : [$this->unitFor($taskId, $tenant)];
        foreach ($units as $unit) {
            $this->state->setPaused($unit->key, $paused);
        }

        return count($units);
    }

    private function unitFor(string $taskId, ?TaskTenant $tenant): TaskUnit
    {
        $task = $this->registry->require($taskId);
        foreach ($task->units() as $unit) {
            if ($tenant === null ? $unit->tenant === null : ($unit->tenant !== null && $unit->tenant->equals($tenant))) {
                return $unit;
            }
        }

        throw new InvalidScheduleException($tenant === null ? 'This task runs per tenant: choose a tenant.' : 'This task does not run for that tenant.');
    }

    /**
     * @return array{string, ?ExecutionRecord} outcome ('ran', 'lock', 'elsewhere' or 'paused') and the record, if any
     */
    private function execute(TaskUnit $unit, DateTimeImmutable $occurrence, bool $manual, StopToken $token, bool $alwaysRecord = false): array
    {
        $task = $unit->task;
        // '#' never appears in task IDs or tenant keys, so a unit lock and an occurrence lock can never collide.
        $lockName = $this->options->lockPrefix . ':' . $unit->key;
        if ($manual && !$task->preventOverlap) {
            $lockName .= '#manual#' . bin2hex(random_bytes(8));
        } elseif (!$task->preventOverlap) {
            $lockName .= '#' . Micro::of($occurrence);
        }

        $lockError = null;
        try {
            $lock = $this->locks->acquire($lockName, $task->lockSeconds);
        } catch (Throwable $error) {
            $lock = null;
            $lockError = $error::class;
        }
        if ($lock === null) {
            $mark = Micro::of($occurrence);
            if (!$alwaysRecord && $lockError === null && ($this->lockNoticed[$unit->key] ?? null) === $mark) {
                return ['lock', null];
            }
            $this->lockNoticed[$unit->key] = $mark;
            $now = $this->clock->now();
            $record = new ExecutionRecord($unit->key, $task->id, $unit->tenant?->key(), TaskStatus::LOCK_UNAVAILABLE, $occurrence, $now, $now, $this->options->runnerId, $manual, errorClass: $lockError);
            $this->history->record($record);
            $this->emit(SchedulerEvent::fromRecord(SchedulerEventType::LOCK_UNAVAILABLE, $record, $now));

            return ['lock', $record];
        }
        unset($this->lockNoticed[$unit->key]);

        $released = false;
        try {
            if (!$manual) {
                // Re-read under the lock: another instance may have run this occurrence, or the unit was paused.
                $fresh = $this->state->get($unit->key);
                if ($fresh !== null && $fresh->paused) {
                    return ['paused', null];
                }
                if ($fresh !== null && $fresh->cursor !== null && $fresh->cursor >= $occurrence) {
                    return ['elsewhere', null];
                }
            }

            $startedAt = $this->clock->now();
            $late = max(0, intdiv(Micro::of($startedAt) - Micro::of($occurrence), 1_000_000));
            $context = new TaskContext(
                $task->id,
                $unit->key,
                $unit->tenant,
                $occurrence,
                $manual,
                $late,
                $task->action->kind === TaskAction::CALLBACK ? [] : $task->action->payload,
                $this->options->runnerId,
                $lock,
                $task->lockSeconds,
                $token,
            );
            $recovered = !$manual && $late > $this->options->lateGraceSeconds;
            $this->emit(new SchedulerEvent(SchedulerEventType::TASK_STARTED, $startedAt, $this->options->runnerId, $unit->key, $task->id, $unit->tenant?->key(), $occurrence, manual: $manual));
            if ($recovered) {
                $this->emit(new SchedulerEvent(SchedulerEventType::OCCURRENCE_RECOVERED, $startedAt, $this->options->runnerId, $unit->key, $task->id, $unit->tenant?->key(), $occurrence, count: $late));
            }

            $result = $this->runner->run($task->action, $context);

            // Move the cursor while still holding the lock: released first, another instance could take the lock,
            // read the old cursor and run the same occurrence again.
            if (!$manual) {
                $this->state->advance($unit->key, $occurrence);
            }
            $released = true;
            if (!$this->release($lock)) {
                $context->markLockLost();
            }
            $finishedAt = $this->clock->now();
            $record = new ExecutionRecord(
                $unit->key,
                $task->id,
                $unit->tenant?->key(),
                $result->status,
                $occurrence,
                $startedAt,
                $finishedAt,
                $this->options->runnerId,
                $manual,
                $recovered,
                $context->isLockLost(),
                $result->errorClass,
                $result->messageId,
            );
            $this->state->saveLastRun($unit->key, $record);
            $this->history->record($record);

            if ($record->lockLost) {
                $this->emit(SchedulerEvent::fromRecord(SchedulerEventType::LOCK_LOST, $record, $finishedAt));
            }
            $this->emit(SchedulerEvent::fromRecord(match ($result->status) {
                TaskStatus::SUCCEEDED => SchedulerEventType::TASK_COMPLETED,
                TaskStatus::DISPATCHED => SchedulerEventType::TASK_DISPATCHED,
                default => SchedulerEventType::TASK_FAILED,
            }, $record, $finishedAt));

            if ($result->isolationBreach) {
                $this->emit(SchedulerEvent::fromRecord(SchedulerEventType::ISOLATION_BREACH, $record, $finishedAt));

                throw new IsolationBreachException('A task left an execution context active; the scheduler stops before running anything else.');
            }

            return ['ran', $record];
        } finally {
            if (!$released) {
                $this->release($lock);
            }
        }
    }

    private function release(TaskLockInterface $lock): bool
    {
        try {
            return $lock->release();
        } catch (Throwable) {
            return false;
        }
    }

    private function waitMilliseconds(TickReport $report): int
    {
        if ($report->deferred) {
            return 200;
        }
        $now = $this->clock->now();
        $wait = $this->options->maxIdleSeconds * 1_000;
        if ($report->lockBlocked) {
            $wait = min($wait, $this->options->lockRetrySeconds * 1_000);
        }
        foreach ($this->status() as $status) {
            $next = $status->nextRun;
            if ($status->paused || $next === null) {
                continue;
            }
            if ($next <= $now) {
                // Still pending after the tick: it waits for a lock (lockRetrySeconds covers it). Wake for the next one.
                $next = $status->unit->task->trigger->nextAfter($now);
                if ($next === null) {
                    continue;
                }
            }
            $until = intdiv(Micro::of($next) - Micro::of($now), 1_000) + 5;
            $wait = min($wait, max(200, $until));
        }

        return $wait;
    }

    private function emit(SchedulerEvent $event): void
    {
        $this->observers->notify($event);
    }
}
