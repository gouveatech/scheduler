<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Support;

use DateTimeImmutable;
use GouveaTech\Scheduler\Event\SchedulerEventType;
use GouveaTech\Scheduler\Execution\ExecutionRecord;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Execution\TaskState;
use GouveaTech\Scheduler\Execution\TaskStatus;
use GouveaTech\Scheduler\Exception\StoreException;
use GouveaTech\Scheduler\Schedule;
use GouveaTech\Scheduler\SchedulerOptions;
use GouveaTech\Scheduler\Store\PdoSchedulerStore;
use GouveaTech\Scheduler\Task\MissedRunPolicy;
use PDO;

/** The same store contract, run against every database: SQLite locally, MySQL 8.4 and PostgreSQL 17 in CI. */
trait StoreConformance
{
    abstract protected function pdo(): PDO;

    private static function stateOf(PdoSchedulerStore $store, string $unitKey): TaskState
    {
        $state = $store->get($unitKey);
        self::assertNotNull($state, 'state of ' . $unitKey);

        return $state;
    }

    protected function store(string $prefix = 'gts_', int $retention = 100): PdoSchedulerStore
    {
        $store = new PdoSchedulerStore($this->pdo(), $prefix, $retention);
        $store->createSchema();
        $store->createSchema(); // idempotent

        return $store;
    }

    private static function record(string $unit, string $at, TaskStatus $status = TaskStatus::SUCCEEDED): ExecutionRecord
    {
        $instant = new DateTimeImmutable($at);

        return new ExecutionRecord($unit, explode('@', $unit)[0], str_contains($unit, '@') ? explode('@', $unit)[1] : null, $status, $instant, $instant, $instant->modify('+1500 milliseconds'), 'runner-1');
    }

    public function testCursorOnlyMovesForwardAndReportsWhoMovedIt(): void
    {
        $store = $this->store();
        self::assertNull($store->get('m'));
        self::assertTrue($store->advance('m', new DateTimeImmutable('2026-03-01T12:00:00.250000Z')));
        self::assertFalse($store->advance('m', new DateTimeImmutable('2026-03-01T12:00:00.250000Z')), 'same cursor: not moved');
        self::assertFalse($store->advance('m', new DateTimeImmutable('2026-03-01T11:00:00Z')), 'never moves back');
        self::assertTrue($store->advance('m', new DateTimeImmutable('2026-03-01T12:01:00Z')));
        self::assertSame('2026-03-01T12:01:00.000000+00:00', self::stateOf($store, 'm')->cursor?->format('Y-m-d\TH:i:s.uP'));

        // Microsecond precision is kept.
        self::assertTrue($store->advance('us', new DateTimeImmutable('2026-03-01T12:00:00.000001Z')));
        self::assertTrue($store->advance('us', new DateTimeImmutable('2026-03-01T12:00:00.000002Z')));
        self::assertSame('000002', self::stateOf($store, 'us')->cursor?->format('u'));
    }

    public function testPausedFlagAndLastRunKeepTheCursor(): void
    {
        $store = $this->store();
        $store->setPaused('p@t:Acme', true);
        self::assertTrue(self::stateOf($store, 'p@t:Acme')->paused);
        self::assertNull(self::stateOf($store, 'p@t:Acme')->cursor);
        self::assertTrue($store->advance('p@t:Acme', new DateTimeImmutable('2026-03-01T12:00:00Z')));
        $store->saveLastRun('p@t:Acme', self::record('p@t:Acme', '2026-03-01T12:00:00Z', TaskStatus::FAILED));
        $state = self::stateOf($store, 'p@t:Acme');
        self::assertTrue($state->paused);
        self::assertSame(TaskStatus::FAILED, $state->lastRun?->status);
        self::assertSame(1_500, $state->lastRun->durationMilliseconds());
        $store->setPaused('p@t:Acme', false);
        self::assertFalse(self::stateOf($store, 'p@t:Acme')->paused);
        self::assertSame('2026-03-01T12:00:00+00:00', self::stateOf($store, 'p@t:Acme')->cursor?->format('c'));
    }

    public function testUnitKeysAreCaseSensitive(): void
    {
        $store = $this->store();
        $store->advance('t@t:Acme', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        $store->advance('t@t:acme', new DateTimeImmutable('2026-03-01T13:00:00Z'));
        self::assertSame('2026-03-01T12:00:00+00:00', self::stateOf($store, 't@t:Acme')->cursor?->format('c'));
        self::assertSame('2026-03-01T13:00:00+00:00', self::stateOf($store, 't@t:acme')->cursor?->format('c'));
        self::assertCount(2, $store->all());
    }

    public function testHistoryRetentionPerUnit(): void
    {
        $store = $this->store('gts_ret_', 3);
        for ($i = 0; $i < 6; $i++) {
            $store->record(self::record('a', '2026-03-01T12:0' . $i . ':00Z'));
        }
        $store->record(self::record('b', '2026-03-01T12:00:00Z'));
        $recent = $store->recent('a', 10);
        self::assertCount(3, $recent);
        self::assertSame(['12:05', '12:04', '12:03'], array_map(static fn (ExecutionRecord $r): string => $r->occurrence->format('H:i'), $recent));
        self::assertCount(4, $store->recent(null, 10));
        self::assertSame('b', $store->recent(null, 1)[0]->unitKey);
    }

    public function testOccurrenceLedgerIsIdempotentAndHistoryUnitKeysStayCaseSensitive(): void
    {
        $store = $this->store('gts_case_');
        $at = new DateTimeImmutable('2026-03-01T12:00:00Z');
        self::assertTrue($store->markHandled('task@t:Acme', $at, TaskStatus::SUCCEEDED));
        self::assertFalse($store->markHandled('task@t:Acme', $at, TaskStatus::FAILED));
        self::assertTrue($store->isHandled('task@t:Acme', $at));
        self::assertFalse($store->isHandled('task@t:acme', $at));
        $store->pruneHandledThrough('task@t:Acme', $at);
        self::assertFalse($store->isHandled('task@t:Acme', $at));

        $store->record(self::record('task@t:Acme', '2026-03-01T12:00:00Z'));
        $store->record(self::record('task@t:acme', '2026-03-01T12:01:00Z'));
        self::assertSame(['task@t:Acme'], array_map(static fn (ExecutionRecord $record): string => $record->unitKey, $store->recent('task@t:Acme')));
        self::assertSame(['task@t:acme'], array_map(static fn (ExecutionRecord $record): string => $record->unitKey, $store->recent('task@t:acme')));
    }

    public function testOccurrenceLedgerRowsStayBoundedBehindAPermanentGapAcrossRestarts(): void
    {
        $store = $this->store('gts_ledger_');
        $store->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        $harness = new Harness('2026-03-01T12:00:00Z', state: $store, history: $store);
        /** @var list<int> $runs */
        $runs = [];
        $schedule = new Schedule();
        $schedule->call('m', static function (TaskContext $context) use (&$runs): void {
            $runs[] = $context->occurrence->getTimestamp();
        })->every(1)->allowOverlapping(600)->missedRuns(MissedRunPolicy::skip(30, 5));
        $options = new SchedulerOptions('ledger-a', skippedCountCap: 5_000, occurrenceLedgerLimit: 8);
        $gap = $harness->locks->tryAcquire('gouveatech-scheduler:m#' . (1_772_366_401 * 1_000_000), 600);
        self::assertNotNull($gap);
        $rows = function (): int {
            $statement = $this->pdo()->query("SELECT COUNT(*) FROM gts_ledger_occurrences WHERE unit_key = 'm'");
            self::assertNotFalse($statement);

            return (int) $statement->fetchColumn();
        };

        $scheduler = $harness->scheduler($schedule, options: $options);
        $max = 0;
        for ($tick = 0; $tick < 40; $tick++) {
            $harness->clock->advance(7);
            $report = $scheduler->runDue();
            $max = max($max, $rows());
        }
        self::assertLessThanOrEqual(7, $max, 'at most the limit, minus the unresolved occurrence, in the real table');
        self::assertGreaterThanOrEqual(4, $max);
        $held = $rows();
        self::assertSame(['m'], $report->ledgerHeld);
        self::assertSame(1, $harness->observer->count(SchedulerEventType::LEDGER_BACKPRESSURE));
        self::assertSame('2026-03-01T12:00:00+00:00', self::stateOf($store, 'm')->cursor?->format('c'));

        // Restart: a new store object and scheduler over the same tables keep the bound and run nothing new.
        $reopened = new PdoSchedulerStore($this->pdo(), 'gts_ledger_');
        $restart = new Harness($harness->clock->now()->format('Y-m-d\TH:i:s.uP'), state: $reopened, history: $reopened, locks: $harness->locks);
        $restarted = $restart->scheduler($schedule, options: new SchedulerOptions('ledger-b', skippedCountCap: 5_000, occurrenceLedgerLimit: 8));
        $ran = count($runs);
        self::assertSame(['m'], $restarted->runDue()->ledgerHeld);
        self::assertSame($ran, count($runs));
        self::assertSame($held, $rows());

        self::assertTrue($gap->release());
        $cursors = [];
        for ($tick = 0; $tick < 100; $tick++) {
            $report = $restarted->runDue();
            self::assertLessThanOrEqual(8, $rows());
            $cursors[] = self::stateOf($reopened, 'm')->cursor?->getTimestamp();
            if ($report->ledgerHeld === [] && !$report->deferred) {
                break;
            }
        }
        $sorted = $cursors;
        sort($sorted);
        self::assertSame($sorted, $cursors, 'the cursor is monotonic');
        self::assertSame($restart->clock->now()->getTimestamp(), self::stateOf($reopened, 'm')->cursor?->getTimestamp());
        self::assertSame(array_values(array_unique($runs)), $runs, 'no occurrence ran twice');
        $skipped = 0;
        foreach ([...$harness->observer->events, ...$restart->observer->events] as $event) {
            if ($event->type === SchedulerEventType::TASK_SKIPPED) {
                $skipped += $event->count;
            }
        }
        self::assertSame(40 * 7, $skipped + count($runs), 'every occurrence ran once or was recorded as skipped: none silently dropped');
        self::assertSame(0, $rows());
    }

    public function testTamperedRowsAreIgnoredAndNeverUnserialized(): void
    {
        $store = $this->store('gts_tamper_');
        $store->record(self::record('a', '2026-03-01T12:00:00Z'));
        $pdo = $this->pdo();
        $pdo->prepare('INSERT INTO gts_tamper_history (unit_key, status, occurrence_us, record) VALUES (?, ?, ?, ?)')
            ->execute(['a', 'succeeded', 0, 'O:8:"stdClass":1:{s:1:"x";s:4:"evil";}']);
        $pdo->prepare('INSERT INTO gts_tamper_history (unit_key, status, occurrence_us, record) VALUES (?, ?, ?, ?)')
            ->execute(['a', 'succeeded', 0, '{"v":1,"unit":"a"}']);
        $pdo->prepare('INSERT INTO gts_tamper_state (unit_key, cursor_us, paused, last_run, updated_us) VALUES (?, ?, ?, ?, ?)')
            ->execute(['b', 1_772_366_400_000_000, 0, 'a:1:{i:0;O:8:"stdClass":0:{}}', 0]);

        self::assertCount(1, $store->recent('a'));
        $state = self::stateOf($store, 'b');
        self::assertNotNull($state->cursor);
        self::assertNull($state->lastRun);
    }

    public function testAPermanentErrorOnALiveConnectionNeitherReconnectsNorIsMasked(): void
    {
        $connections = [];
        $store = new PdoSchedulerStore(function () use (&$connections): PDO {
            return $connections[] = $this->pdo();
        }, 'gts_perm_');
        $store->createSchema();
        self::assertTrue($store->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z')));
        $this->pdo()->exec('DROP TABLE gts_perm_state');
        try {
            $store->advance('m', new DateTimeImmutable('2026-03-01T12:01:00Z'));
            self::fail('A missing table must fail.');
        } catch (StoreException $error) {
            self::assertStringNotContainsString('gts_perm_state', $error->getMessage());
        }
        self::assertCount(1, $connections, 'the connection still answers, so it is not replaced');
    }

    public function testTablesAreSeparatedByPrefix(): void
    {
        $one = $this->store('gts_one_');
        $two = $this->store('gts_two_');
        $one->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z'));
        self::assertNull($two->get('m'));
        self::assertTrue($one->sharedAcrossProcesses());
    }
}
