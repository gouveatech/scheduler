<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

use DateTimeImmutable;
use GouveaTech\Scheduler\Clock\SystemClock;
use GouveaTech\Scheduler\Contract\ClockInterface;
use GouveaTech\Scheduler\Contract\ExecutionHistoryInterface;
use GouveaTech\Scheduler\Contract\OccurrenceLedgerInterface;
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
 * For every unit (task × tenant) the state store keeps a cursor: the last contiguous occurrence handled. A tick
 * plans occurrences in (cursor, now] under the missed-run policy, takes the unit or occurrence lock, re-reads state,
 * runs the task and confirms its lease before moving state. Overlapping runs use an occurrence ledger to keep later
 * completions behind earlier gaps. Delivery remains at-least-once, not exactly-once.
 */
final class Scheduler
{
    private readonly ObserverList $observers;

    private readonly OccurrencePlanner $planner;

    /** @var array<string, int> unit key => occurrence (µs) whose held lock was already recorded by this process */
    private array $lockNoticed = [];

    private ?int $runDueBucket = null;

    private int $runDueSequence = 0;

    /** @var array<string, true> units whose backward clock was already reported by this process */
    private array $clockNoticed = [];

    /** @var array<string, int> unit key => cursor (µs) whose ledger backpressure was already reported by this process */
    private array $ledgerNoticed = [];

    /** @var array<string, array{int, DateTimeImmutable}> unit key => [cursor (µs), last admissible occurrence] */
    private array $ledgerHorizons = [];

    private bool $overlapValidated = false;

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
        $this->assertOverlapSupported();
        $now = $this->clock->now();
        $records = [];
        $budget = $this->options->maxRunsPerTick;
        $deferred = false;
        $lockBlocked = false;
        $ledgerHeld = [];

        $units = $this->registry->units();
        $unitCount = count($units);
        if ($unitCount > 1) {
            // scheduler:run is commonly a fresh process on each cron tick. The time bucket rotates those processes;
            // a per-instance sequence also rotates rapid ticks inside scheduler:work.
            // Fresh scheduler:run processes commonly start once per minute. Use that cadence directly so custom
            // maxIdleSeconds values cannot alias successive cron invocations to the same rotation slot.
            $bucket = intdiv($now->getTimestamp(), 60);
            if ($bucket !== $this->runDueBucket) {
                $this->runDueBucket = $bucket;
                $this->runDueSequence = 0;
            }
            $rotation = (($bucket % $unitCount) + $unitCount + $this->runDueSequence++) % $unitCount;
            $units = array_map(
                static fn (int $offset): TaskUnit => $units[($rotation + $offset) % $unitCount],
                range(0, $unitCount - 1),
            );
        }

        foreach ($units as $unit) {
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
            if (!$unit->task->preventOverlap && $this->state instanceof OccurrenceLedgerInterface) {
                // Recover a terminal ledger write if the previous process died before advancing the cursor.
                $this->advanceHandledPrefix($unit, $now, $this->state);
                $cursor = $this->state->get($unit->key)->cursor ?? $cursor;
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

            $skipBlocked = false;
            $skipMore = false;
            if ($plan->skippedOccurrences !== []) {
                $skipped = $this->skip($unit, $plan->skippedOccurrences, $plan->skippedCapped, $now);
                $skipBlocked = $skipped['blocked'];
                $skipMore = $skipped['more'];
                $lockBlocked = $lockBlocked || $skipped['blocked'];
                $deferred = $deferred || $skipped['blocked'] || $skipped['more'];
                $record = $skipped['record'];
                if ($record !== null) {
                    $records[] = $record;
                }
                if ($skipped['blocked'] && $unit->task->preventOverlap) {
                    continue;
                }
            }

            $run = $plan->run;
            $held = false;
            if (!$unit->task->preventOverlap) {
                // Bound the ledger: only occurrences close enough to the durable cursor may run and leave a marker.
                $cursor = $this->state->get($unit->key)->cursor ?? $cursor;
                [$run, $trimmed] = $this->withinLedger($unit, $cursor, $run);
                // A skipped range still being marked in chunks is progress, not a gap, unless the gap blocks it.
                $held = ($trimmed && ($skipBlocked || !$skipMore)) || ($skipBlocked && $plan->skippedCapped && $run === []);
            }

            $ranAny = false;
            $lockedAny = false;
            foreach ($run as $occurrence) {
                if ($token->isRequested() || $budget <= 0) {
                    $deferred = true;
                    break;
                }
                [$outcome, $record] = $this->execute($unit, $occurrence, false, $token);
                if ($record !== null) {
                    $records[] = $record;
                }
                if ($outcome === 'lock') {
                    // Only a lock really held by another owner stalls the unit; a lock backend error is a failure.
                    $lockedAny = $lockedAny || $record === null || $record->errorClass === null;
                    $lockBlocked = true;
                    if ($unit->task->preventOverlap) {
                        break; // later occurrences of this unit wait behind the running one
                    }
                    continue;
                }
                if ($outcome === 'ran') {
                    $ranAny = true;
                    $budget--;
                }
                if ($outcome === 'paused') {
                    break;
                }
            }

            if (!$unit->task->preventOverlap) {
                // Nothing could run, an earlier occurrence is held elsewhere and more is due: the unit is stalled behind it.
                $held = $held || ($lockedAny && !$ranAny && $plan->morePending);
                if ($held) {
                    $ledgerHeld[] = $unit->key;
                    $lockBlocked = true;
                    $this->noticeLedgerBackpressure($unit, $this->state->get($unit->key)->cursor ?? $cursor, $now);
                } else {
                    unset($this->ledgerNoticed[$unit->key]);
                }
            }
        }

        return new TickReport($now, $records, $deferred, $lockBlocked, $ledgerHeld);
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
        $this->assertOverlapSupported();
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
            $run = $plan->run;
            if (!$unit->task->preventOverlap && $state?->cursor !== null) {
                [$run] = $this->withinLedger($unit, $state->cursor, $run);
            }
            foreach ($run as $occurrence) {
                if ($this->state instanceof OccurrenceLedgerInterface && $this->state->isHandled($unit->key, $occurrence)) {
                    continue;
                }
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
                if ($this->state instanceof OccurrenceLedgerInterface && $this->state->isHandled($unit->key, $occurrence)) {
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

            // Confirm ownership before claiming a terminal result. A lease lost during handler execution leaves the
            // occurrence recoverable after expiry, with the documented at-least-once effect semantics.
            if (!$context->renewLock()) {
                $context->markLockLost();
            }
            if (!$manual && !$context->isLockLost()) {
                if (!$task->preventOverlap && $this->state instanceof OccurrenceLedgerInterface) {
                    $this->state->markHandled($unit->key, $occurrence, $result->status);
                    $this->advanceHandledPrefix($unit, $this->clock->now(), $this->state);
                } else {
                    // Move the cursor while still holding the lock: released first, another instance could take the
                    // lock, read the old cursor and run the same occurrence again.
                    $this->state->advance($unit->key, $occurrence);
                }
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
        $now = $this->clock->now();
        $wait = $this->options->maxIdleSeconds * 1_000;
        if ($report->lockBlocked) {
            $wait = min($wait, $this->options->lockRetrySeconds * 1_000);
        } elseif ($report->deferred) {
            return 200;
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

    /**
     * @param list<DateTimeImmutable> $occurrences
     * @return array{record: ExecutionRecord|null, blocked: bool, more: bool}
     */
    private function skip(TaskUnit $unit, array $occurrences, bool $capped, DateTimeImmutable $now): array
    {
        $ledger = !$unit->task->preventOverlap && $this->state instanceof OccurrenceLedgerInterface ? $this->state : null;
        $more = false;
        if ($ledger !== null) {
            // Skipped markers obey the same ledger bound; the rest of the range is skipped on a later tick. Trimming
            // first also bounds the isHandled queries below to the limit.
            $cursor = $this->state->get($unit->key)?->cursor;
            if ($cursor !== null) {
                [$occurrences, $more] = $this->withinLedger($unit, $cursor, $occurrences);
            }
        }
        $toSkip = $ledger === null ? $occurrences : array_values(array_filter(
            $occurrences,
            fn (DateTimeImmutable $occurrence): bool => !$ledger->isHandled($unit->key, $occurrence),
        ));
        if ($toSkip === []) {
            return ['record' => null, 'blocked' => false, 'more' => $more];
        }

        $unitLock = null;
        try {
            if ($unit->task->preventOverlap) {
                try {
                    $unitLock = $this->locks->acquire($this->options->lockPrefix . ':' . $unit->key, $unit->task->lockSeconds);
                } catch (Throwable) {
                    $unitLock = null;
                }
                if ($unitLock === null || !$this->renew($unitLock, $unit->task->lockSeconds)) {
                    return ['record' => null, 'blocked' => true, 'more' => $more];
                }
            }

            $newlySkipped = [];
            $blocked = false;
            if ($ledger !== null) {
                foreach ($toSkip as $occurrence) {
                    $occurrenceLock = null;
                    try {
                        $occurrenceLock = $this->locks->acquire($this->options->lockPrefix . ':' . $unit->key . '#' . Micro::of($occurrence), $unit->task->lockSeconds);
                    } catch (Throwable) {
                        $occurrenceLock = null;
                    }
                    if ($occurrenceLock === null || !$this->renew($occurrenceLock, $unit->task->lockSeconds)) {
                        $blocked = true;
                        if ($occurrenceLock !== null) {
                            $this->release($occurrenceLock);
                        }
                        break;
                    }
                    try {
                        if ($ledger->markHandled($unit->key, $occurrence, TaskStatus::SKIPPED)) {
                            $newlySkipped[] = $occurrence;
                        }
                    } finally {
                        $this->release($occurrenceLock);
                    }
                }
                $this->advanceHandledPrefix($unit, $now, $ledger);
            } elseif ($this->state->advance($unit->key, $toSkip[count($toSkip) - 1])) {
                $newlySkipped = $toSkip;
            }
            $record = null;
            if ($newlySkipped !== []) {
                $record = new ExecutionRecord(
                    $unit->key,
                    $unit->task->id,
                    $unit->tenant?->key(),
                    TaskStatus::SKIPPED,
                    $newlySkipped[count($newlySkipped) - 1],
                    $now,
                    $now,
                    $this->options->runnerId,
                    skippedCount: count($newlySkipped),
                    skippedCountCapped: $capped,
                    skippedFrom: $newlySkipped[0],
                );
                $this->history->record($record);
                $this->emit(SchedulerEvent::fromRecord(SchedulerEventType::TASK_SKIPPED, $record, $now));
            }

            return ['record' => $record, 'blocked' => $blocked, 'more' => $more];
        } finally {
            if ($unitLock !== null) {
                $this->release($unitLock);
            }
        }
    }

    private function renew(TaskLockInterface $lock, int $seconds): bool
    {
        try {
            return $lock->renew($seconds);
        } catch (Throwable) {
            return false;
        }
    }

    private function advanceHandledPrefix(TaskUnit $unit, DateTimeImmutable $now, OccurrenceLedgerInterface $ledger): void
    {
        $cursor = $this->state->get($unit->key)?->cursor;
        if ($cursor === null) {
            return;
        }
        // A prior process may have advanced the cursor and died before pruning. Rows at or behind the
        // durable cursor can never be needed for recovery, so prune them on every overlapping tick.
        $ledger->pruneHandledThrough($unit->key, $cursor);
        $original = $cursor;
        $limit = max($this->options->skippedCountCap + $this->options->maxRunsPerTick, $this->options->occurrenceLedgerLimit) + 1;
        for ($checked = 0; $checked < $limit; $checked++) {
            $next = $unit->task->trigger->nextAfter($cursor);
            if ($next === null || $next > $now || !$ledger->isHandled($unit->key, $next)) {
                break;
            }
            $cursor = $next;
        }
        if ($cursor > $original && $this->state->advance($unit->key, $cursor)) {
            $ledger->pruneHandledThrough($unit->key, $cursor);
        }
    }

    /** Validate every enabled overlapping task before anything runs: a bad configuration never runs half a tick. */
    private function assertOverlapSupported(): void
    {
        if ($this->overlapValidated) {
            return;
        }
        foreach ($this->registry->units() as $unit) {
            if (!$unit->task->enabled || $unit->task->preventOverlap) {
                continue;
            }
            if (!($this->state instanceof OccurrenceLedgerInterface)) {
                throw new InvalidScheduleException('Tasks using allowOverlapping require a state store with an occurrence ledger.');
            }
            if ($unit->task->missedRunPolicy()->maxRuns > $this->options->occurrenceLedgerLimit) {
                throw new InvalidScheduleException('The occurrence ledger limit must be at least the missed-run maxRuns of every allowOverlapping task.');
            }
        }
        $this->overlapValidated = true;
    }

    /**
     * Keep only the occurrences among the first occurrenceLedgerLimit after the cursor. The cursor only moves
     * forward, so a stale cursor can only make this stricter: every marker stays within the limit of the durable
     * cursor, across processes. Returns the admitted occurrences and whether any were held back.
     *
     * @param list<DateTimeImmutable> $occurrences oldest first
     * @return array{list<DateTimeImmutable>, bool}
     */
    private function withinLedger(TaskUnit $unit, DateTimeImmutable $cursor, array $occurrences): array
    {
        if ($occurrences === []) {
            return [[], false];
        }
        $last = $occurrences[count($occurrences) - 1];
        $mark = Micro::of($cursor);
        $cached = $this->ledgerHorizons[$unit->key] ?? null;
        if ($cached !== null && $cached[0] === $mark) {
            $horizon = $cached[1];
            if ($last <= $horizon) {
                return [$occurrences, false];
            }
        } else {
            // Walk only as far as needed: in normal operation the last planned occurrence is a few steps away.
            $horizon = $cursor;
            for ($position = 0; $position < $this->options->occurrenceLedgerLimit; $position++) {
                $horizon = $unit->task->trigger->nextAfter($horizon);
                if ($horizon === null || $horizon >= $last) {
                    return [$occurrences, false];
                }
            }
            // A full walk is only needed while the unit is held; remember it until the cursor moves.
            $this->ledgerHorizons[$unit->key] = [$mark, $horizon];
        }
        $admitted = array_values(array_filter($occurrences, static fn (DateTimeImmutable $occurrence): bool => $occurrence <= $horizon));

        return [$admitted, count($admitted) < count($occurrences)];
    }

    private function noticeLedgerBackpressure(TaskUnit $unit, DateTimeImmutable $cursor, DateTimeImmutable $now): void
    {
        $mark = Micro::of($cursor);
        if (($this->ledgerNoticed[$unit->key] ?? null) === $mark) {
            return;
        }
        $this->ledgerNoticed[$unit->key] = $mark;
        $this->emit(new SchedulerEvent(
            SchedulerEventType::LEDGER_BACKPRESSURE,
            $now,
            $this->options->runnerId,
            $unit->key,
            $unit->task->id,
            $unit->tenant?->key(),
            $unit->task->trigger->nextAfter($cursor),
            count: $this->options->occurrenceLedgerLimit,
            reason: 'earlier_occurrence_unresolved',
        ));
    }

    private function emit(SchedulerEvent $event): void
    {
        $this->observers->notify($event);
    }
}
