<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Unit;

use DateTimeImmutable;
use GouveaTech\Scheduler\Contract\IsolationGuardInterface;
use GouveaTech\Scheduler\Contract\SchedulerObserverInterface;
use GouveaTech\Scheduler\Contract\SleeperInterface;
use GouveaTech\Scheduler\Contract\TaskHandlerInterface;
use GouveaTech\Scheduler\Event\SchedulerEvent;
use GouveaTech\Scheduler\Event\SchedulerEventType;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Exception\IsolationBreachException;
use GouveaTech\Scheduler\Exception\SchedulerException;
use GouveaTech\Scheduler\Exception\StoreException;
use GouveaTech\Scheduler\Exception\TaskHandlerNotFoundException;
use GouveaTech\Scheduler\Execution\ExecutionRecord;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Execution\TaskRunner;
use GouveaTech\Scheduler\Execution\TaskStatus;
use GouveaTech\Scheduler\Handler\TaskHandlerRegistry;
use GouveaTech\Scheduler\Internal\Micro;
use GouveaTech\Scheduler\Lock\CacheLockProvider;
use GouveaTech\Scheduler\Schedule;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerOptions;
use GouveaTech\Scheduler\StopToken;
use GouveaTech\Scheduler\Store\InMemoryExecutionHistory;
use GouveaTech\Scheduler\Store\InMemoryStateStore;
use GouveaTech\Scheduler\Task\MissedRunPolicy;
use GouveaTech\Scheduler\Task\TaskTenant;
use GouveaTech\Scheduler\Tests\Support\CacheClock;
use GouveaTech\Scheduler\Tests\Support\Harness;
use GouveaTech\Scheduler\Tests\Support\HookedStateStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SchedulerTest extends TestCase
{
    private ?Scheduler $nestedScheduler = null;

    /** @var list<string> */
    private array $runs = [];

    private function recorder(string $label): \Closure
    {
        return function (TaskContext $context) use ($label): void {
            $this->runs[] = $label . ' ' . $context->occurrence->setTimezone(new \DateTimeZone('UTC'))->format('H:i');
        };
    }

    private function secondsRecorder(string $label): \Closure
    {
        return function (TaskContext $context) use ($label): void {
            $this->runs[] = $label . ' ' . $context->occurrence->setTimezone(new \DateTimeZone('UTC'))->format('H:i:s');
        };
    }

    public function testRunsEachDueOccurrenceOnce(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('every-minute', $this->recorder('m'))->everyMinute();
        $scheduler = $h->scheduler($schedule);

        $first = $scheduler->runDue();
        self::assertSame(['m 12:00'], $this->runs);
        self::assertSame(1, $first->count(TaskStatus::SUCCEEDED));
        self::assertSame([], $scheduler->runDue()->records, 'the same occurrence never runs twice');

        $h->clock->advance(60);
        $scheduler->runDue();
        self::assertSame(['m 12:00', 'm 12:01'], $this->runs);
        self::assertSame('2026-03-01T12:01:00+00:00', $h->state->get('every-minute')?->cursor?->format('c'));
    }

    public function testFirstSightOnlyLooksBackBriefly(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('hourly', $this->recorder('h'))->hourlyAt(59);
        $schedule->call('once-past', $this->recorder('o'))->once(new DateTimeImmutable('2026-03-01T08:00:00Z'));
        $h->scheduler($schedule)->runDue();

        self::assertSame([], $this->runs, 'deploying a task never replays its past');
        self::assertSame('2026-03-01T11:59:30+00:00', $h->state->get('hourly')?->cursor?->format('c'), 'the first-sight cursor is persisted');
    }

    public function testSkipPolicyRunsRecentOccurrencesAndRecordsOlderOnesOnce(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute()->missedRuns(MissedRunPolicy::skip(120));
        $scheduler = $h->scheduler($schedule);
        $scheduler->runDue();

        $h->clock->advance(3_600 * 30); // 30 hours down
        $firstChunk = $scheduler->runDue();
        self::assertSame(['m 12:00'], $this->runs, 'recent runs wait until the bounded skip backlog is drained');
        $skipped = $firstChunk->records[0];
        self::assertSame(TaskStatus::SKIPPED, $skipped->status);
        self::assertSame(1_000, $skipped->skippedCount);
        self::assertTrue($skipped->skippedCountCapped, 'the first bounded chunk reports that more skipped occurrences remain');
        self::assertSame('2026-03-01T12:01:00+00:00', $skipped->skippedFrom?->format('c'));
        self::assertSame('2026-03-02T04:40:00+00:00', $skipped->occurrence->format('c'));
        self::assertTrue($firstChunk->deferred);

        $secondChunk = $scheduler->runDue();
        self::assertSame('2026-03-02T17:58:00+00:00', $secondChunk->records[0]->occurrence->format('c'));
        self::assertSame(['m 12:00', 'm 17:59', 'm 18:00'], $this->runs);
        self::assertSame([], $scheduler->runDue()->records, 'nothing is skipped or run twice');
    }

    public function testLatestPolicyRunsOnlyTheMostRecentOccurrence(): void
    {
        $h = new Harness('2026-03-01T03:00:30Z');
        $schedule = new Schedule();
        $schedule->call('daily', $this->recorder('d'))->dailyAt('03:00')->missedRuns(MissedRunPolicy::latest());
        $scheduler = $h->scheduler($schedule);
        $scheduler->runDue();
        self::assertSame(['d 03:00'], $this->runs);

        $h->clock->set('2026-03-05T10:00:00Z');
        $report = $scheduler->runDue();
        self::assertSame(['d 03:00', 'd 03:00'], $this->runs);
        self::assertSame('2026-03-05T03:00:00+00:00', $report->records[1]->occurrence->format('c'));
        self::assertTrue($report->records[1]->recovered, 'seven hours late: reported as recovered');
        self::assertSame(3, $report->records[0]->skippedCount);
        self::assertSame(1, $h->observer->count(SchedulerEventType::OCCURRENCE_RECOVERED));
    }

    public function testCatchUpRunsPendingOccurrencesInBoundedBatches(): void
    {
        $h = new Harness('2026-03-01T00:00:30Z');
        $schedule = new Schedule();
        $schedule->call('hourly', $this->recorder('h'))->hourly()->missedRuns(MissedRunPolicy::catchUp(2, 4 * 3_600));
        $scheduler = $h->scheduler($schedule);
        $scheduler->runDue();
        $this->runs = [];

        $h->clock->set('2026-03-01T06:00:30Z'); // 01:00..06:00 pending; 01:00 is older than 4 h
        $report = $scheduler->runDue();
        self::assertSame(['h 03:00', 'h 04:00'], $this->runs, 'oldest first, two per tick');
        self::assertSame(2, $report->records[0]->skippedCount);
        self::assertTrue($report->deferred);
        $scheduler->runDue();
        $scheduler->runDue();
        self::assertSame(['h 03:00', 'h 04:00', 'h 05:00', 'h 06:00'], $this->runs);
        self::assertFalse($scheduler->runDue()->deferred);
    }

    public function testAYearOfDowntimeCostsBoundedWork(): void
    {
        $h = new Harness('2026-01-01T00:00:30Z');
        $schedule = new Schedule('America/New_York');
        $schedule->call('m', $this->recorder('m'))->everyMinute()->missedRuns(MissedRunPolicy::catchUp(10, 31_622_400));
        $scheduler = $h->scheduler($schedule);
        $scheduler->runDue();
        $h->clock->set('2027-01-01T00:00:30Z');
        $start = hrtime(true);
        $report = $scheduler->runDue();
        self::assertSame(10, $report->count(TaskStatus::SUCCEEDED), 'no storm: at most maxRuns per tick');
        self::assertLessThan(5.0, (hrtime(true) - $start) / 1e9);
    }

    public function testBackwardClockRunsNothingUntilItCatchesUp(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute();
        $scheduler = $h->scheduler($schedule);
        $scheduler->runDue();
        $h->clock->set('2026-03-01T11:00:00Z');
        self::assertSame([], $scheduler->runDue()->records);
        self::assertSame([], $scheduler->runDue()->records);
        self::assertSame(1, $h->observer->count(SchedulerEventType::CLOCK_BEHIND), 'reported once, not on every tick');
        $h->clock->set('2026-03-01T12:01:10Z');
        $scheduler->runDue();
        self::assertSame(['m 12:00', 'm 12:01'], $this->runs);
    }

    public function testMaxRunsPerTickIsGlobal(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        for ($i = 0; $i < 5; $i++) {
            $schedule->call('t' . $i, $this->recorder('t' . $i))->everyMinute();
        }
        $scheduler = $h->scheduler($schedule, options: new SchedulerOptions('r', maxRunsPerTick: 3));
        $report = $scheduler->runDue();
        self::assertCount(3, $this->runs);
        self::assertTrue($report->deferred);
        $scheduler->runDue();
        self::assertCount(5, $this->runs);
    }

    public function testGlobalRunBudgetRotatesAcrossFreshTicks(): void
    {
        $h = new Harness('2026-03-01T12:00:05Z');
        $schedule = new Schedule();
        $schedule->call('a', $this->recorder('a'))->every(1)->missedRuns(MissedRunPolicy::catchUp(100, 3_600));
        $schedule->call('b', $this->recorder('b'))->every(1)->missedRuns(MissedRunPolicy::catchUp(100, 3_600));
        $scheduler = $h->scheduler($schedule, options: new SchedulerOptions('test-runner', maxRunsPerTick: 1, maxIdleSeconds: 1));

        $scheduler->runDue();
        $scheduler->runDue();

        self::assertCount(2, $this->runs);
        self::assertNotSame(strtok($this->runs[0], ' '), strtok($this->runs[1], ' '), 'a unit cannot monopolize repeated one-run ticks');
    }

    public function testGlobalRunBudgetRotatesAcrossFreshMinuteProcessesWithCustomIdleLimit(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('a', $this->recorder('a'))->everyMinute();
        $schedule->call('b', $this->recorder('b'))->everyMinute();
        $options = new SchedulerOptions('test-runner', maxRunsPerTick: 1, maxIdleSeconds: 30);

        $first = $h->scheduler($schedule, options: $options)->runDue();
        $h->clock->advance(60);
        $second = $h->scheduler($schedule, options: $options)->runDue();

        self::assertCount(1, $first->records);
        self::assertCount(1, $second->records);
        self::assertNotSame($first->records[0]->unitKey, $second->records[0]->unitKey, 'successive fresh cron processes rotate the shared budget');
    }

    public function testSkippedRangeDoesNotPassAnActiveUnitLease(): void
    {
        $h = new Harness('2026-03-01T12:09:00Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute()->missedRuns(MissedRunPolicy::skip(60));
        $scheduler = $h->scheduler($schedule);
        $h->state->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        $owner = $h->locks->tryAcquire('gouveatech-scheduler:m', 60);
        self::assertNotNull($owner);

        $report = $scheduler->runDue();
        self::assertTrue($report->lockBlocked);
        self::assertSame('2026-03-01T12:00:00+00:00', $h->state->get('m')?->cursor?->format('c'));
        self::assertSame([], $this->runs);

        self::assertTrue($owner->release());
        $scheduler->runDue();
        self::assertSame('2026-03-01T12:09:00+00:00', $h->state->get('m')->cursor->format('c'));
    }

    public function testBlockedSkippedRangeDoesNotRunANewerOccurrenceAfterAOneTimeLockFailure(): void
    {
        $h = new Harness('2026-03-01T12:09:00Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute()->missedRuns(MissedRunPolicy::skip(60));
        $provider = new class (new CacheLockProvider($h->locks)) implements \GouveaTech\Scheduler\Contract\TaskLockProviderInterface {
            private bool $blocked = false;

            public function __construct(private readonly CacheLockProvider $inner)
            {
            }

            public function acquire(string $name, int $seconds): ?\GouveaTech\Scheduler\Contract\TaskLockInterface
            {
                if ($name === 'gouveatech-scheduler:m' && !$this->blocked) {
                    $this->blocked = true;

                    return null;
                }

                return $this->inner->acquire($name, $seconds);
            }

            public function sharedAcrossProcesses(): bool
            {
                return false;
            }

            public function sharedAcrossHosts(): bool
            {
                return false;
            }
        };
        $h->state->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        $scheduler = new Scheduler($schedule->registry(), $h->state, $h->history, $provider, new TaskRunner(), $h->clock, new SchedulerOptions('r'));

        $report = $scheduler->runDue();

        self::assertTrue($report->lockBlocked);
        self::assertSame('2026-03-01T12:00:00+00:00', $h->state->get('m')?->cursor?->format('c'));
        self::assertSame([], $this->runs);
    }

    public function testOverlappingSkipStopsAtAnActiveOccurrenceAndPreservesLaterCompletions(): void
    {
        $h = new Harness('2026-03-01T12:09:00Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute()->allowOverlapping(60)->missedRuns(MissedRunPolicy::skip(60));
        $scheduler = $h->scheduler($schedule);
        $h->state->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        $oldest = new DateTimeImmutable('2026-03-01T12:01:00Z');
        $owner = $h->locks->tryAcquire('gouveatech-scheduler:m#' . ($oldest->getTimestamp() * 1_000_000), 60);
        self::assertNotNull($owner);

        $blocked = $scheduler->runDue();
        self::assertTrue($blocked->lockBlocked);
        self::assertSame('2026-03-01T12:00:00+00:00', $h->state->get('m')?->cursor?->format('c'));
        self::assertSame(['m 12:08', 'm 12:09'], $this->runs);

        self::assertTrue($owner->release());
        $scheduler->runDue();
        self::assertSame('2026-03-01T12:09:00+00:00', $h->state->get('m')->cursor->format('c'));
        self::assertSame(['m 12:08', 'm 12:09'], $this->runs, 'later handled occurrences are not repeated after the gap is skipped');
    }

    public function testOverlappingOutOfOrderCompletionKeepsTheEarlierGapRecoverable(): void
    {
        $h = new Harness('2026-03-01T12:00:05Z');
        $h->state->advance('overlap', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        $schedule = new Schedule();
        $nestedRan = false;
        $schedule->call('overlap', function (TaskContext $context) use (&$nestedRan): void {
            if (!$nestedRan && $context->occurrence->format('s') === '01') {
                $nestedRan = true;
                $this->nestedScheduler?->runDue();
            }
            $this->runs[] = 'overlap ' . $context->occurrence->format('H:i:s');
        })->every(1)->allowOverlapping(60)->missedRuns(MissedRunPolicy::catchUp(10, 60));
        $scheduler = $h->scheduler($schedule);
        $this->nestedScheduler = $h->scheduler($schedule);

        $scheduler->runDue();

        self::assertSame(5, count($this->runs));
        $times = array_map(static fn (string $run): string => substr($run, -8), $this->runs);
        sort($times);
        self::assertSame(['12:00:01', '12:00:02', '12:00:03', '12:00:04', '12:00:05'], $times);
        self::assertSame('2026-03-01T12:00:05+00:00', $h->state->get('overlap')?->cursor?->format('c'));
    }

    public function testOverlappingLedgerRecoversCursorAfterProcessDiesBetweenMarkerAndAdvance(): void
    {
        $state = new InMemoryStateStore();
        $h = new Harness('2026-03-01T12:00:02Z', state: $state);
        $state->advance('overlap', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        self::assertTrue($state->markHandled('overlap', new DateTimeImmutable('2026-03-01T12:00:01Z'), TaskStatus::SUCCEEDED));
        self::assertTrue($state->markHandled('overlap', new DateTimeImmutable('2026-03-01T12:00:02Z'), TaskStatus::SUCCEEDED));
        $schedule = new Schedule();
        $schedule->call('overlap', $this->recorder('overlap'))->every(1)->allowOverlapping(60)->missedRuns(MissedRunPolicy::catchUp(5, 60));

        $report = $h->scheduler($schedule)->runDue();

        self::assertSame([], $report->records);
        self::assertSame([], $this->runs);
        self::assertSame('2026-03-01T12:00:02+00:00', $h->state->get('overlap')?->cursor?->format('c'));
    }

    public function testOverlappingLedgerPrunesRowsLeftBehindAfterCursorAdvance(): void
    {
        $state = new InMemoryStateStore();
        $cursor = new DateTimeImmutable('2026-03-01T12:00:01Z');
        $h = new Harness('2026-03-01T12:00:01Z', state: $state);
        $state->advance('overlap', $cursor);
        self::assertTrue($state->markHandled('overlap', $cursor, TaskStatus::SUCCEEDED));
        $schedule = new Schedule();
        $schedule->call('overlap', $this->recorder('overlap'))->every(1)->allowOverlapping(60);

        $h->scheduler($schedule)->runDue();

        self::assertFalse($state->isHandled('overlap', $cursor));
        self::assertSame([], $this->runs);
    }

    public function testOverlappingCatchUpStalledBehindAnUnresolvedOccurrenceIsReportedAndLosesNothing(): void
    {
        $h = new Harness('2026-03-01T12:00:10Z');
        $h->state->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        $schedule = new Schedule();
        $schedule->call('m', $this->secondsRecorder('m'))->every(1)->allowOverlapping(60)->missedRuns(MissedRunPolicy::catchUp(3, 86_400));

        try {
            $h->scheduler($schedule, options: new SchedulerOptions('test-runner', occurrenceLedgerLimit: 2))->runDue();
            self::fail('A ledger limit below the policy maxRuns must be rejected.');
        } catch (InvalidScheduleException $invalid) {
            self::assertStringContainsString('occurrence ledger limit', $invalid->getMessage());
        }

        $scheduler = $h->scheduler($schedule, options: new SchedulerOptions('test-runner', occurrenceLedgerLimit: 3));
        $owner = $h->locks->tryAcquire('gouveatech-scheduler:m#' . (1_772_366_401 * 1_000_000), 60);
        self::assertNotNull($owner);

        self::assertSame(['12:00:01', '12:00:02', '12:00:03'], array_map(
            static fn ($due): string => $due->occurrence->format('H:i:s'),
            $scheduler->due(),
        ));
        $first = $scheduler->runDue();
        self::assertSame([], $first->ledgerHeld, 'work was done this tick: not stalled');
        self::assertSame(['m 12:00:02', 'm 12:00:03'], $this->runs);
        $stalled = $scheduler->runDue();
        self::assertSame(['m'], $stalled->ledgerHeld, 'nothing can run, the oldest occurrence is held and more is due');
        self::assertTrue($stalled->lockBlocked, 'scheduler:work waits lockRetrySeconds, it does not spin');
        self::assertFalse($stalled->hasFailures(), 'backpressure is a wait, not a failure');
        $scheduler->runDue();
        self::assertCount(2, $this->runs, 'held occurrences do not run while the earlier one is unresolved');
        self::assertSame(2, self::markers($h->state, 'm'));
        self::assertSame(1, $h->observer->count(SchedulerEventType::LEDGER_BACKPRESSURE), 'one diagnostic per open gap, not one per tick');
        $event = array_values(array_filter($h->observer->events, static fn (SchedulerEvent $e): bool => $e->type === SchedulerEventType::LEDGER_BACKPRESSURE))[0];
        self::assertSame(3, $event->count);
        self::assertSame('2026-03-01T12:00:01+00:00', $event->occurrence?->format('c'), 'the event names the unresolved occurrence');
        self::assertSame('2026-03-01T12:00:00+00:00', self::cursorOf($h, 'm')->format('c'));

        self::assertTrue($owner->release());
        $cursors = [];
        for ($tick = 0; $tick < 10; $tick++) {
            $report = $scheduler->runDue();
            $cursors[] = Micro::of(self::cursorOf($h, 'm'));
            if ($report->ledgerHeld === [] && !$report->deferred) {
                break;
            }
        }
        $sorted = $cursors;
        sort($sorted);
        self::assertSame($sorted, $cursors, 'the cursor is monotonic');
        self::assertSame('2026-03-01T12:00:10+00:00', self::cursorOf($h, 'm')->format('c'));
        $occurrences = array_map(static fn (string $run): string => substr($run, 2), $this->runs);
        self::assertCount(10, $occurrences);
        self::assertSame(array_unique($occurrences), $occurrences, 'no occurrence ran twice');
        self::assertSame(0, self::markers($h->state, 'm'), 'markers are pruned once the prefix is contiguous');
        self::assertSame(0, $h->observer->count(SchedulerEventType::TASK_SKIPPED), 'catch-up kept every held occurrence: nothing discarded');
    }

    public function testOverlappingLedgerLimitAlsoBoundsSkippedMarkersAndReportsACappedBlockedRange(): void
    {
        $h = new Harness('2026-03-01T12:00:00Z');
        $h->state->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        $schedule = new Schedule();
        $schedule->call('m', $this->secondsRecorder('m'))->every(1)->allowOverlapping(600)->missedRuns(MissedRunPolicy::latest());
        $scheduler = $h->scheduler($schedule, options: new SchedulerOptions('test-runner', skippedCountCap: 50_000, occurrenceLedgerLimit: 20));
        $owner = $h->locks->tryAcquire('gouveatech-scheduler:m#' . (1_772_366_401 * 1_000_000), 600);
        self::assertNotNull($owner);

        $max = 0;
        for ($tick = 0; $tick < 60; $tick++) {
            $h->clock->advance(3);
            $report = $scheduler->runDue();
            $max = max($max, self::markers($h->state, 'm'));
        }
        self::assertLessThanOrEqual(19, $max, 'a permanent gap never keeps more markers than the limit, whatever skippedCountCap is');
        self::assertSame(['m'], $report->ledgerHeld);
        self::assertSame(1, $h->observer->count(SchedulerEventType::LEDGER_BACKPRESSURE));

        // A new process over the same state reports the held unit again and still adds nothing.
        $restarted = $h->scheduler($schedule, options: new SchedulerOptions('test-runner-2', skippedCountCap: 50_000, occurrenceLedgerLimit: 20));
        $before = count($this->runs);
        self::assertSame(['m'], $restarted->runDue()->ledgerHeld);
        self::assertSame($before, count($this->runs));
        self::assertSame(2, $h->observer->count(SchedulerEventType::LEDGER_BACKPRESSURE));

        self::assertTrue($owner->release());
        for ($tick = 0; $tick < 20; $tick++) {
            $report = $restarted->runDue();
            self::assertLessThanOrEqual(20, self::markers($h->state, 'm'));
            if ($report->ledgerHeld === [] && !$report->deferred) {
                break;
            }
        }
        self::assertSame($h->clock->now()->format('c'), $h->state->get('m')?->cursor?->format('c'));
        $occurrences = array_map(static fn (string $run): string => substr($run, 2), $this->runs);
        self::assertSame(array_unique($occurrences), $occurrences, 'no occurrence ran twice');
        $skipped = 0;
        foreach ($h->observer->events as $event) {
            if ($event->type === SchedulerEventType::TASK_SKIPPED) {
                $skipped += $event->count;
            }
        }
        $total = 60 * 3;
        self::assertSame($total, $skipped + count($occurrences), 'every occurrence either ran once or was recorded as skipped');
    }

    public function testALockBackendFailureIsAFailureNotLedgerBackpressure(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $h->state->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        $schedule = new Schedule();
        $schedule->call('m', $this->secondsRecorder('m'))->every(1)->allowOverlapping(60)->missedRuns(MissedRunPolicy::catchUp(3, 86_400));
        $provider = new class () implements \GouveaTech\Scheduler\Contract\TaskLockProviderInterface {
            public function acquire(string $name, int $seconds): ?\GouveaTech\Scheduler\Contract\TaskLockInterface
            {
                throw new RuntimeException('lock backend down');
            }

            public function sharedAcrossProcesses(): bool
            {
                return true;
            }

            public function sharedAcrossHosts(): bool
            {
                return true;
            }
        };
        $scheduler = new Scheduler($schedule->registry(), $h->state, $h->history, $provider, new TaskRunner(), $h->clock, new SchedulerOptions('r'), [$h->observer]);

        foreach ([1, 2] as $_tick) {
            $report = $scheduler->runDue();
            self::assertSame([], $report->ledgerHeld, 'a failing lock backend is not reported as an unresolved earlier occurrence');
            self::assertTrue($report->hasFailures());
        }
        self::assertSame(0, $h->observer->count(SchedulerEventType::LEDGER_BACKPRESSURE));
        self::assertSame([], $this->runs);
    }

    public function testAnInvalidLedgerLimitIsRejectedBeforeAnyTaskRuns(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('a', $this->recorder('a'))->everyMinute();
        $schedule->call('b', $this->recorder('b'))->every(1)->allowOverlapping(60)->missedRuns(MissedRunPolicy::catchUp(10, 86_400));
        $scheduler = $h->scheduler($schedule, options: new SchedulerOptions('r', occurrenceLedgerLimit: 5));

        foreach ([$scheduler->runDue(...), $scheduler->due(...)] as $call) {
            try {
                $call();
                self::fail('A ledger limit below an overlapping task\'s maxRuns must be rejected.');
            } catch (InvalidScheduleException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([], $this->runs, 'no unit ran before the configuration was rejected');
        self::assertNull($h->state->get('a'), 'no state was written either');
        self::assertSame(['a', 'b'], array_map(static fn ($task): string => $task->id, $scheduler->registry()->all()), 'listing tasks still works');
    }

    private static function cursorOf(Harness $h, string $unitKey): DateTimeImmutable
    {
        $cursor = $h->state->get($unitKey)?->cursor;
        self::assertNotNull($cursor);

        return $cursor;
    }

    private static function markers(object $store, string $unitKey): int
    {
        $handled = (new \ReflectionProperty($store, 'handled'))->getValue($store);
        self::assertIsArray($handled);
        $unit = $handled[$unitKey] ?? [];
        self::assertIsArray($unit);

        return count($unit);
    }

    public function testFailureKeepsOnlyTheExceptionClass(): void
    {
        $h = new Harness();
        $schedule = new Schedule();
        $schedule->call('fails', static function (): void {
            throw new RuntimeException('password=synthetic-secret-123');
        })->everyMinute();
        $scheduler = $h->scheduler($schedule);
        $report = $scheduler->runDue();

        $record = $report->records[0];
        self::assertSame(TaskStatus::FAILED, $record->status);
        self::assertSame(RuntimeException::class, $record->errorClass);
        self::assertTrue($report->hasFailures());
        self::assertStringNotContainsString('synthetic-secret', $record->toJson());
        foreach ($h->observer->events as $event) {
            self::assertStringNotContainsString('synthetic-secret', (string) json_encode($event->toArray()));
        }
        self::assertSame([], $scheduler->runDue()->records, 'a failed occurrence is not retried by the scheduler');
    }

    public function testRegisteredHandlersReceiveThePayload(): void
    {
        $h = new Harness();
        $handler = new class () implements TaskHandlerInterface {
            /** @var list<array<array-key, mixed>> */
            public array $payloads = [];

            public function handle(TaskContext $context, array $payload): void
            {
                $this->payloads[] = $payload;
            }
        };
        $created = 0;
        $handlers = (new TaskHandlerRegistry())->register('reports.build', function () use ($handler, &$created): TaskHandlerInterface {
            $created++;

            return $handler;
        });
        $schedule = new Schedule();
        $schedule->handler('reports', 'reports.build', ['report' => 'synthetic-sales'])->everyMinute();
        $schedule->handler('missing', 'reports.unknown')->everyMinute();
        $report = $h->scheduler($schedule, new TaskRunner($handlers))->runDue();

        self::assertSame([['report' => 'synthetic-sales']], $handler->payloads);
        self::assertSame(1, $created);
        self::assertSame(TaskHandlerNotFoundException::class, $report->records[1]->errorClass, 'an unknown name is a failure, never a class lookup');
    }

    public function testQueueTaskWithoutDispatcherFails(): void
    {
        $h = new Harness();
        $schedule = new Schedule();
        $schedule->dispatch('queued', 'reports.build')->everyMinute();
        $report = $h->scheduler($schedule)->runDue();
        self::assertSame(SchedulerException::class, $report->records[0]->errorClass);
    }

    public function testHeldLockBlocksTheOccurrenceWithoutMovingTheCursor(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute();
        $scheduler = $h->scheduler($schedule);

        $other = $h->locks->tryAcquire('gouveatech-scheduler:m', 60);
        self::assertNotNull($other);
        $report = $scheduler->runDue();
        self::assertSame(TaskStatus::LOCK_UNAVAILABLE, $report->records[0]->status);
        self::assertNull($report->records[0]->errorClass);
        self::assertTrue($report->lockBlocked);
        self::assertFalse($report->hasFailures(), 'a lock held by another owner is not a failure');
        self::assertSame([], $scheduler->runDue()->records, 'recorded once per occurrence, not on every tick');
        self::assertSame([], $this->runs);
        self::assertSame('2026-03-01T11:59:30+00:00', $h->state->get('m')?->cursor?->format('c'));

        self::assertTrue($other->release());
        $h->clock->advance(20);
        $scheduler->runDue();
        self::assertSame(['m 12:00'], $this->runs, 'runs once the other owner is done, within the tolerance');
    }

    public function testOverlappingTasksUseOccurrenceLocks(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute()->allowOverlapping(60);
        $scheduler = $h->scheduler($schedule);
        $unitLock = $h->locks->tryAcquire('gouveatech-scheduler:m', 60);
        self::assertNotNull($unitLock);
        $scheduler->runDue();
        self::assertSame(['m 12:00'], $this->runs, 'the unit lock does not block overlapping tasks');
    }

    public function testATaskIdContainingTheSuffixCannotShareAnotherTasksLock(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('x', $this->recorder('x'))->everyMinute()->allowOverlapping(60);
        $schedule->call('x:1772366400000000', $this->recorder('y'))->everyMinute();
        $h->scheduler($schedule)->runDue();
        self::assertSame(['x 12:00', 'y 12:00'], $this->runs);
    }

    public function testLostLockIsReportedAndAnotherOwnersLockIsNeverReleased(): void
    {
        $cacheClock = new CacheClock();
        $locks = Harness::lockManagerWithClock($cacheClock);
        $h = new Harness('2026-03-01T12:00:30Z', locks: $locks);
        $stolen = null;
        $schedule = new Schedule();
        $schedule->call('slow', function (TaskContext $context) use ($cacheClock, $locks, &$stolen): void {
            $cacheClock->advance(10); // the 5 s lease expires during the task
            $stolen = $locks->tryAcquire('gouveatech-scheduler:slow', 60);
            self::assertFalse($context->renewLock(), 'renewal of an expired lease taken by another owner fails');
            self::assertTrue($context->isLockLost());
        })->everyMinute()->withoutOverlapping(5);
        $report = $h->scheduler($schedule)->runDue();

        self::assertNotNull($stolen, 'another owner could take the expired lock');
        self::assertTrue($report->records[0]->lockLost);
        self::assertSame('2026-03-01T11:59:30+00:00', $h->state->get('slow')?->cursor?->format('c'), 'a lost lease does not claim a terminal occurrence');
        self::assertSame(1, $h->observer->count(SchedulerEventType::LOCK_LOST));
        self::assertNull($locks->tryAcquire('gouveatech-scheduler:slow', 60), 'the new owner still holds its lock');
        self::assertTrue($stolen->release());
    }

    public function testCooperativeRenewalKeepsTheLock(): void
    {
        $cacheClock = new CacheClock();
        $locks = Harness::lockManagerWithClock($cacheClock);
        $h = new Harness('2026-03-01T12:00:30Z', locks: $locks);
        $schedule = new Schedule();
        $schedule->call('long', function (TaskContext $context) use ($cacheClock, $locks): void {
            for ($step = 0; $step < 5; $step++) {
                $cacheClock->advance(3);
                self::assertTrue($context->renewLock());
                self::assertNull($locks->tryAcquire('gouveatech-scheduler:long', 60), 'nobody else can take a renewed lock');
            }
        })->everyMinute()->withoutOverlapping(5);
        $report = $h->scheduler($schedule)->runDue();
        self::assertSame(TaskStatus::SUCCEEDED, $report->records[0]->status);
        self::assertFalse($report->records[0]->lockLost);
        self::assertNotNull($locks->tryAcquire('gouveatech-scheduler:long', 60), 'released after the task');
    }

    public function testStateIsReReadUnderTheLock(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute();
        $scheduler = $h->scheduler($schedule);
        $scheduler->runDue();
        $h->clock->advance(60);

        // Another instance runs 12:01 between this instance's plan and its lock: the store applies that write right
        // before the read made under the lock.
        $store = new HookedStateStore($h->state);
        $other = new Scheduler($schedule->registry(), $store, $h->history, new CacheLockProvider($h->locks), new TaskRunner(), $h->clock, new SchedulerOptions('r2'));
        $store->beforeGet = static function (int $read, string $unitKey, HookedStateStore $store): void {
            if ($read === 2) {
                $store->inner->advance($unitKey, new DateTimeImmutable('2026-03-01T12:01:00Z'));
            }
        };
        self::assertSame([], $other->runDue()->records);
        self::assertSame(['m 12:00'], $this->runs);
        self::assertSame(2, $store->reads);
    }

    public function testTheCursorMovesBeforeTheLockIsReleased(): void
    {
        // Regression: releasing first let another process take the lock, read the old cursor and run the same
        // occurrence again (found by the six-process SQLite test).
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute();
        $seen = [];
        $provider = new class (new CacheLockProvider($h->locks), $h->state, $seen) implements \GouveaTech\Scheduler\Contract\TaskLockProviderInterface {
            /** @param list<?string> $seen */
            public function __construct(private readonly CacheLockProvider $inner, private readonly \GouveaTech\Scheduler\Contract\TaskStateStoreInterface $state, private array &$seen)
            {
            }

            public function acquire(string $name, int $seconds): ?\GouveaTech\Scheduler\Contract\TaskLockInterface
            {
                $lock = $this->inner->acquire($name, $seconds);
                if ($lock === null) {
                    return null;
                }
                $state = $this->state;
                $seen = &$this->seen;

                return new class ($lock, $state, $seen) implements \GouveaTech\Scheduler\Contract\TaskLockInterface {
                    /** @param list<?string> $seen */
                    public function __construct(private readonly \GouveaTech\Scheduler\Contract\TaskLockInterface $lock, private readonly \GouveaTech\Scheduler\Contract\TaskStateStoreInterface $state, private array &$seen)
                    {
                    }

                    public function renew(int $seconds): bool
                    {
                        return $this->lock->renew($seconds);
                    }

                    public function release(): bool
                    {
                        $this->seen[] = $this->state->get('m')?->cursor?->format('H:i');

                        return $this->lock->release();
                    }
                };
            }

            public function sharedAcrossProcesses(): bool
            {
                return false;
            }

            public function sharedAcrossHosts(): bool
            {
                return false;
            }
        };
        $scheduler = new Scheduler($schedule->registry(), $h->state, $h->history, $provider, new TaskRunner(), $h->clock, new SchedulerOptions('r'));
        $scheduler->runDue();
        self::assertSame(['12:00'], $seen, 'at release time the cursor already shows the occurrence as handled');
    }

    public function testPerTenantUnitsHaveTheirOwnStateAndLocks(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('t', function (TaskContext $context): void {
            $this->runs[] = (string) $context->tenant?->key();
        })->everyMinute()->forTenants(TaskTenant::integer(1), TaskTenant::text('acme'));
        $scheduler = $h->scheduler($schedule);
        $held = $h->locks->tryAcquire('gouveatech-scheduler:t@i:1', 60);
        self::assertNotNull($held);
        $scheduler->runDue();
        self::assertSame(['t:acme'], $this->runs, 'one tenant\'s lock never blocks another tenant');
        self::assertNull($h->state->get('t@i:1')?->lastRun);
        self::assertSame(TaskStatus::SUCCEEDED, $h->state->get('t@t:acme')?->lastRun?->status);
    }

    public function testManualRunDoesNotMoveTheCursorAndRespectsTheLock(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->dailyAt('03:00');
        $schedule->call('per-tenant', $this->recorder('p'))->daily()->forTenants(TaskTenant::integer(5));
        $scheduler = $h->scheduler($schedule);

        $record = $scheduler->runNow('m');
        self::assertTrue($record->manual);
        self::assertSame(TaskStatus::SUCCEEDED, $record->status);
        self::assertNull($h->state->get('m')?->cursor);

        $held = $h->locks->tryAcquire('gouveatech-scheduler:m', 60);
        self::assertNotNull($held);
        self::assertSame(TaskStatus::LOCK_UNAVAILABLE, $scheduler->runNow('m')->status);
        self::assertSame(TaskStatus::LOCK_UNAVAILABLE, $scheduler->runNow('m')->status, 'manual runs always report');

        self::assertSame(TaskStatus::SUCCEEDED, $scheduler->runNow('per-tenant', TaskTenant::integer(5))->status);
        try {
            $scheduler->runNow('per-tenant');
            self::fail('A per-tenant task needs a tenant.');
        } catch (InvalidScheduleException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(InvalidScheduleException::class);
        $scheduler->runNow('per-tenant', TaskTenant::integer(6));
    }

    public function testPauseAndResume(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute();
        $schedule->call('off', $this->recorder('off'))->everyMinute()->disabled();
        $scheduler = $h->scheduler($schedule);
        self::assertSame(1, $scheduler->pause('m'));
        $scheduler->runDue();
        self::assertSame([], $this->runs);
        $scheduler->resume('m');
        $scheduler->runDue();
        self::assertSame(['m 12:00'], $this->runs, 'resumed within the tolerance; disabled tasks never run');
    }

    public function testStatusDueAndNextRuns(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule('America/Sao_Paulo');
        $schedule->call('m', $this->recorder('m'))->everyMinute();
        $schedule->call('d', $this->recorder('d'))->dailyAt('09:00');
        $scheduler = $h->scheduler($schedule);
        self::assertCount(2, $scheduler->due(), "09:00 in Sao Paulo is 12:00Z: both tasks are due");
        self::assertSame([], $this->runs, 'due() runs nothing');

        $next = $scheduler->nextRuns('d', 3);
        self::assertSame(['2026-03-02 09:00 -03:00', '2026-03-03 09:00 -03:00', '2026-03-04 09:00 -03:00'], array_map(static fn (DateTimeImmutable $d): string => $d->format('Y-m-d H:i P'), $next));

        $scheduler->runDue();
        $status = $scheduler->status();
        self::assertSame('m', $status[0]->unit->key);
        self::assertSame(TaskStatus::SUCCEEDED, $status[0]->lastRun?->status);
        self::assertSame('2026-03-01T12:01:00+00:00', $status[0]->nextRun?->setTimezone(new \DateTimeZone('UTC'))->format('c'));
        self::assertSame(['state_shared' => false, 'history_shared' => false, 'locks_across_processes' => false, 'locks_across_hosts' => false], $scheduler->guarantees());
        self::assertSame(TaskStatus::SUCCEEDED, $scheduler->history('m')[0]->status);

        $this->expectException(InvalidScheduleException::class);
        $scheduler->nextRuns('d', 101);
    }

    public function testObserverFailuresNeverBreakScheduling(): void
    {
        $h = new Harness();
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute();
        $broken = new class () implements SchedulerObserverInterface {
            public function onSchedulerEvent(SchedulerEvent $event): void
            {
                throw new RuntimeException('observer down');
            }
        };
        $scheduler = new Scheduler($schedule->registry(), $h->state, $h->history, new CacheLockProvider($h->locks), new TaskRunner(), $h->clock, new SchedulerOptions('r'), [$broken, $h->observer]);
        $scheduler->runDue();
        self::assertCount(1, $this->runs);
        self::assertSame(2, $scheduler->observerFailures());
        self::assertSame([SchedulerEventType::TASK_STARTED->value, SchedulerEventType::TASK_COMPLETED->value], $h->observer->types());
    }

    public function testIsolationBreachIsRecordedThenStopsTheScheduler(): void
    {
        $h = new Harness();
        $leaky = new class () implements IsolationGuardInterface {
            public bool $dirty = false;

            public function assertClean(): void
            {
                if ($this->dirty) {
                    throw new IsolationBreachException('leak');
                }
            }
        };
        $schedule = new Schedule();
        $schedule->call('a', static function () use ($leaky): void {
            $leaky->dirty = true;
        })->everyMinute();
        $schedule->call('b', $this->recorder('b'))->everyMinute();
        $scheduler = $h->scheduler($schedule, new TaskRunner(guards: [$leaky]));
        try {
            $scheduler->runDue();
            self::fail('An isolation breach must stop the scheduler.');
        } catch (IsolationBreachException) {
        }
        self::assertSame([], $this->runs, 'nothing else runs after a breach');
        self::assertSame(TaskStatus::FAILED, $h->state->get('a')?->lastRun?->status);
        self::assertSame(1, $h->observer->count(SchedulerEventType::ISOLATION_BREACH));
        self::assertNotNull($h->locks->tryAcquire('gouveatech-scheduler:a', 5), 'the lock was released');
    }

    public function testWorkLoopSleepsUntilTheNextOccurrenceAndStops(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute();
        $scheduler = $h->scheduler($schedule);
        $sleeps = [];
        $sleeper = new class ($h, $sleeps) implements SleeperInterface {
            /** @param list<int> $sleeps */
            public function __construct(private readonly Harness $h, private array &$sleeps)
            {
            }

            public function sleep(int $milliseconds, StopToken $token): void
            {
                $this->sleeps[] = $milliseconds;
                $this->h->clock->advance(intdiv($milliseconds + 999, 1_000));
                if (count($this->sleeps) === 3) {
                    $token->request('test_stop');
                }
            }
        };
        $report = $scheduler->work(new StopToken(), $sleeper);
        self::assertSame('test_stop', $report->stopReason);
        self::assertSame(3, $report->ticks);
        self::assertSame(30_005, $sleeps[0], 'sleeps until just after the next minute, not a fixed poll');
        self::assertSame(['m 12:00', 'm 12:01', 'm 12:02'], $this->runs);
        self::assertSame(3, $report->total(TaskStatus::SUCCEEDED));
        self::assertSame(SchedulerEventType::SCHEDULER_STARTED->value, $h->observer->types()[0]);
        self::assertSame(SchedulerEventType::SCHEDULER_STOPPED->value, $h->observer->types()[count($h->observer->events) - 1]);
    }

    public function testWorkLoopBacksOffWhileTheStoreFails(): void
    {
        $h = new Harness();
        $failing = new HookedStateStore();
        $failures = 3;
        $failing->beforeGet = static function () use (&$failures): void {
            if ($failures > 0) {
                $failures--;

                throw new StoreException('The scheduler store failed (SQLSTATE HY000).');
            }
        };
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute();
        $scheduler = new Scheduler($schedule->registry(), $failing, new InMemoryExecutionHistory(), new CacheLockProvider($h->locks), new TaskRunner(), $h->clock, new SchedulerOptions('r'), [$h->observer]);
        $waits = [];
        $sleeper = new class ($waits) implements SleeperInterface {
            /** @param list<int> $waits */
            public function __construct(private array &$waits)
            {
            }

            public function sleep(int $milliseconds, StopToken $token): void
            {
                $this->waits[] = $milliseconds;
            }
        };
        $report = $scheduler->work(new StopToken(), $sleeper, 4);
        self::assertSame([1_000, 2_000, 4_000], $waits);
        self::assertSame(3, $report->storeFailures);
        self::assertSame(['m 12:00'], $this->runs);
        self::assertSame(3, $h->observer->count(SchedulerEventType::STORE_UNAVAILABLE));
    }

    public function testRunDueReportsStoreFailures(): void
    {
        $h = new Harness();
        $failing = new HookedStateStore();
        $failing->beforeAdvance = static function (): void {
            throw new StoreException('The scheduler store failed (SQLSTATE 08006).');
        };
        $schedule = new Schedule();
        $schedule->call('m', $this->recorder('m'))->everyMinute();
        $scheduler = new Scheduler($schedule->registry(), $failing, new InMemoryExecutionHistory(), new CacheLockProvider($h->locks), new TaskRunner(), $h->clock);
        $this->expectException(StoreException::class);
        $scheduler->runDue();
    }

    public function testStopTokenBetweenTasks(): void
    {
        $h = new Harness();
        $token = new StopToken();
        $schedule = new Schedule();
        $schedule->call('a', function () use ($token): void {
            $this->runs[] = 'a';
            $token->request();
        })->everyMinute();
        $schedule->call('b', $this->recorder('b'))->everyMinute();
        $report = $h->scheduler($schedule)->runDue($token);
        self::assertSame(['a'], $this->runs, 'the running task finishes; no new task starts');
        self::assertTrue($report->deferred);
    }

    public function testStopFileToken(): void
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gts-stop-' . bin2hex(random_bytes(4));
        $token = StopToken::withStopFile($path);
        self::assertFalse($token->isRequested());
        file_put_contents($path, '');
        try {
            self::assertTrue($token->isRequested());
            self::assertSame('stop_file', $token->reason());
        } finally {
            unlink($path);
        }
    }

    public function testOccurrenceKeysAreStableAndDistinct(): void
    {
        $h = new Harness('2026-03-01T12:00:30Z');
        $keys = [];
        $schedule = new Schedule();
        $schedule->call('m', static function (TaskContext $context) use (&$keys): void {
            $keys[] = $context->occurrenceKey();
        })->everyMinute()->forTenants(TaskTenant::integer(1), TaskTenant::integer(2));
        $scheduler = $h->scheduler($schedule);
        $scheduler->runDue();
        $scheduler->runNow('m', TaskTenant::integer(1));
        self::assertCount(3, array_unique($keys));
        foreach ($keys as $key) {
            self::assertMatchesRegularExpression('/\Agts1-[0-9a-f]{48}\z/', $key);
        }
    }

    public function testExecutionRecordsRoundTripAndRejectTampering(): void
    {
        $record = new ExecutionRecord('m@t:acme', 'm', 't:acme', TaskStatus::FAILED, new DateTimeImmutable('2026-03-01T12:00:00Z'), new DateTimeImmutable('2026-03-01T12:00:01.25Z'), new DateTimeImmutable('2026-03-01T12:00:02.5Z'), 'runner:1', false, true, true, RuntimeException::class);
        $copy = ExecutionRecord::fromJson($record->toJson());
        self::assertEquals($record->toArray(), $copy->toArray());
        self::assertSame(1_250, $copy->durationMilliseconds());

        foreach ([
            'O:8:"stdClass":0:{}',
            '{"v":1}',
            str_replace('"failed"', '"exploded"', $record->toJson()),
            str_replace('"m@t:acme"', '"m@t:acme\\n"', $record->toJson()),
            str_replace('"RuntimeException"', '"Evil Class; rm"', $record->toJson()),
            str_replace('"v":1', '"v":2', $record->toJson()),
            str_repeat('[', 5_000),
        ] as $tampered) {
            try {
                ExecutionRecord::fromJson($tampered);
                self::fail('Tampered record accepted: ' . substr($tampered, 0, 40));
            } catch (StoreException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOptionsAreValidated(): void
    {
        foreach ([
            static fn (): SchedulerOptions => new SchedulerOptions('bad id'),
            static fn (): SchedulerOptions => new SchedulerOptions('r', maxRunsPerTick: 0),
            static fn (): SchedulerOptions => new SchedulerOptions('r', maxIdleSeconds: 0),
            static fn (): SchedulerOptions => new SchedulerOptions('r', lockPrefix: 'a:b'),
            static fn (): SchedulerOptions => new SchedulerOptions('r', occurrenceLedgerLimit: 0),
            static fn (): SchedulerOptions => new SchedulerOptions('r', occurrenceLedgerLimit: 100_001),
        ] as $invalid) {
            try {
                $invalid();
                self::fail('Invalid options accepted.');
            } catch (InvalidScheduleException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9._-]+:\d+:[0-9a-f]{8}\z/', (new SchedulerOptions())->runnerId);
    }
}
