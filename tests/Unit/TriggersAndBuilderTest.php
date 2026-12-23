<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Schedule;
use GouveaTech\Scheduler\Task\MissedRunPolicy;
use GouveaTech\Scheduler\Task\ScheduledTask;
use GouveaTech\Scheduler\Task\TaskAction;
use GouveaTech\Scheduler\Task\TaskTenant;
use GouveaTech\Scheduler\TaskBuilder;
use GouveaTech\Scheduler\Time\AmbiguousTimePolicy;
use GouveaTech\Scheduler\Trigger\IntervalTrigger;
use GouveaTech\Scheduler\Trigger\OnceTrigger;
use GouveaTech\Scheduler\Trigger\TimeWindow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TriggersAndBuilderTest extends TestCase
{
    private static function utc(string $instant): DateTimeImmutable
    {
        return new DateTimeImmutable($instant, new DateTimeZone('UTC'));
    }

    private static function at(?DateTimeImmutable $date): string
    {
        self::assertNotNull($date);

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function task(string $zone = 'UTC'): TaskBuilder
    {
        return (new Schedule($zone))->call('demo.task', static function (): void {
        });
    }

    public function testIntervalUsesAbsoluteTimeThroughDaylightSaving(): void
    {
        $trigger = new IntervalTrigger(3_600, new DateTimeImmutable('@0'), new DateTimeZone('America/New_York'));
        self::assertSame('2026-03-08T07:00:00Z', self::at($trigger->nextAfter(self::utc('2026-03-08T06:30:00Z'))));
        self::assertSame('2026-03-08T08:00:00Z', self::at($trigger->nextAfter(self::utc('2026-03-08T07:00:00Z'))));
        self::assertSame('2026-03-08T07:00:00Z', self::at($trigger->previousAtOrBefore(self::utc('2026-03-08T07:59:59Z'))));
        self::assertSame('2026-11-01T06:00:00Z', self::at($trigger->nextAfter(self::utc('2026-11-01T05:00:00Z'))));
    }

    public function testIntervalAnchor(): void
    {
        $trigger = new IntervalTrigger(90, self::utc('2026-03-01T10:00:00Z'));
        self::assertSame('2026-03-01T10:00:00Z', self::at($trigger->nextAfter(self::utc('2026-01-01T00:00:00Z'))));
        self::assertNull($trigger->previousAtOrBefore(self::utc('2026-03-01T09:59:59Z')));
        self::assertSame('2026-03-01T10:01:30Z', self::at($trigger->nextAfter(self::utc('2026-03-01T10:00:00Z'))));
        self::assertNull($trigger->nextAfter(self::utc('9999-12-31T23:59:30Z')));
    }

    public function testOnce(): void
    {
        $trigger = new OnceTrigger(self::utc('2026-06-01T08:00:00Z'));
        self::assertSame('2026-06-01T08:00:00Z', self::at($trigger->nextAfter(self::utc('2026-05-01T00:00:00Z'))));
        self::assertNull($trigger->nextAfter(self::utc('2026-06-01T08:00:00Z')));
        self::assertSame('2026-06-01T08:00:00Z', self::at($trigger->previousAtOrBefore(self::utc('2026-06-01T08:00:00Z'))));
        self::assertNull($trigger->previousAtOrBefore(self::utc('2026-06-01T07:59:59Z')));
    }

    public function testTimeWindowWrapsMidnight(): void
    {
        $window = new TimeWindow('22:00', '06:00', new DateTimeZone('America/Sao_Paulo'));
        self::assertTrue($window->contains(self::utc('2026-03-02T02:00:00Z'))); // 23:00 local
        self::assertTrue($window->contains(self::utc('2026-03-02T08:59:00Z'))); // 05:59 local
        self::assertFalse($window->contains(self::utc('2026-03-02T09:00:00Z'))); // 06:00 local: end is exclusive
        self::assertFalse($window->contains(self::utc('2026-03-02T15:00:00Z')));
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidWindows(): iterable
    {
        yield 'empty window' => ['09:00', '09:00'];
        yield 'bad hour' => ['24:00', '06:00'];
        yield 'bad minute' => ['09:60', '10:00'];
        yield 'no colon' => ['0900', '1000'];
        yield 'seconds' => ['09:00:00', '10:00'];
        yield 'injection' => ["09:00\n", '10:00'];
    }

    #[DataProvider('invalidWindows')]
    public function testInvalidWindows(string $start, string $end): void
    {
        $this->expectException(InvalidScheduleException::class);
        new TimeWindow($start, $end, new DateTimeZone('UTC'));
    }

    public function testWindowedTriggerOnlyRunsInsideTheWindow(): void
    {
        $trigger = self::task()->everyMinutes(15)->between('09:00', '10:00')->build()->trigger;
        self::assertSame('2026-03-02T09:00:00Z', self::at($trigger->nextAfter(self::utc('2026-03-02T07:10:00Z'))));
        self::assertSame('2026-03-02T09:45:00Z', self::at($trigger->nextAfter(self::utc('2026-03-02T09:30:00Z'))));
        self::assertSame('2026-03-03T09:00:00Z', self::at($trigger->nextAfter(self::utc('2026-03-02T09:45:00Z'))));
        self::assertSame('2026-03-02T09:45:00Z', self::at($trigger->previousAtOrBefore(self::utc('2026-03-02T23:00:00Z'))));
    }

    public function testStartAndEndDates(): void
    {
        $trigger = self::task()->daily()->startsAt(self::utc('2026-03-05T00:00:00Z'))->endsAt(self::utc('2026-03-07T00:00:00Z'))->build()->trigger;
        self::assertSame('2026-03-05T00:00:00Z', self::at($trigger->nextAfter(self::utc('2026-03-01T00:00:00Z'))));
        self::assertSame('2026-03-06T00:00:00Z', self::at($trigger->nextAfter(self::utc('2026-03-05T00:00:00Z'))));
        self::assertNull($trigger->nextAfter(self::utc('2026-03-07T00:00:00Z')));
        self::assertNull($trigger->previousAtOrBefore(self::utc('2026-03-04T23:59:59Z')));
        self::assertSame('2026-03-07T00:00:00Z', self::at($trigger->previousAtOrBefore(self::utc('2026-03-20T00:00:00Z'))));
    }

    public function testEndBeforeStartIsRejected(): void
    {
        $this->expectException(InvalidScheduleException::class);
        self::task()->daily()->startsAt(self::utc('2026-03-07T00:00:00Z'))->endsAt(self::utc('2026-03-05T00:00:00Z'))->build();
    }

    public function testBuilderTimings(): void
    {
        $from = self::utc('2026-03-04T10:07:00Z'); // a Wednesday
        $cases = [
            'everyMinute' => [self::task()->everyMinute(), '2026-03-04T10:08:00Z'],
            'everyMinutes' => [self::task()->everyMinutes(10), '2026-03-04T10:10:00Z'],
            'hourly' => [self::task()->hourly(), '2026-03-04T11:00:00Z'],
            'hourlyAt' => [self::task()->hourlyAt(30), '2026-03-04T10:30:00Z'],
            'everyHours' => [self::task()->everyHours(6, 15), '2026-03-04T12:15:00Z'],
            'daily' => [self::task()->daily(), '2026-03-05T00:00:00Z'],
            'dailyAt' => [self::task()->dailyAt('18:45'), '2026-03-04T18:45:00Z'],
            'weekdays' => [self::task()->weekdays('08:00'), '2026-03-05T08:00:00Z'],
            'weekends' => [self::task()->weekends('09:00'), '2026-03-07T09:00:00Z'],
            'weekly' => [self::task()->weekly(), '2026-03-08T00:00:00Z'],
            'weeklyOn' => [self::task()->weeklyOn(5, '17:00'), '2026-03-06T17:00:00Z'],
            'monthly' => [self::task()->monthly(), '2026-04-01T00:00:00Z'],
            'monthlyOn' => [self::task()->monthlyOn(31, '23:00'), '2026-03-31T23:00:00Z'],
            'cron' => [self::task()->cron('@yearly'), '2027-01-01T00:00:00Z'],
            'every' => [self::task()->every(300), '2026-03-04T10:10:00Z'],
            'once' => [self::task()->once(self::utc('2026-03-04T12:00:00Z')), '2026-03-04T12:00:00Z'],
        ];
        foreach ($cases as $name => [$builder, $expected]) {
            self::assertSame($expected, self::at($builder->build()->trigger->nextAfter($from)), $name);
        }
    }

    public function testMonthlyOnSkipsMonthsWithoutThatDay(): void
    {
        $trigger = self::task()->monthlyOn(31)->build()->trigger;
        self::assertSame('2026-05-31T00:00:00Z', self::at($trigger->nextAfter(self::utc('2026-03-31T00:00:00Z'))));
    }

    public function testBuilderTimeZoneAndPolicies(): void
    {
        $task = self::task('UTC')->dailyAt('01:30')->timezone('America/New_York')->onAmbiguousTime(AmbiguousTimePolicy::LAST)->build();
        self::assertSame('America/New_York', $task->trigger->timezone()->getName());
        self::assertSame('2026-11-01T06:30:00Z', self::at($task->trigger->nextAfter(self::utc('2026-10-31T12:00:00Z'))));
    }

    public function testBuilderOptions(): void
    {
        $task = self::task()->everyMinute()->allowOverlapping(60)->missedRuns(MissedRunPolicy::catchUp(5, 3_600))
            ->forTenants(TaskTenant::integer(7), TaskTenant::text('acme'))->disabled()->description('Synthetic demo task')->build();
        self::assertFalse($task->preventOverlap);
        self::assertSame(60, $task->lockSeconds);
        self::assertSame(MissedRunPolicy::CATCH_UP, $task->missedRunPolicy()->mode);
        self::assertFalse($task->enabled);
        self::assertSame(['demo.task@i:7', 'demo.task@t:acme'], array_map(static fn ($unit): string => $unit->key, $task->units()));
        self::assertSame(MissedRunPolicy::SKIP, self::task()->everyMinute()->build()->missedRunPolicy()->mode);
        self::assertTrue(self::task()->everyMinute()->build()->preventOverlap);
    }

    /** @return iterable<string, array{\Closure(TaskBuilder): mixed}> */
    public static function invalidBuilders(): iterable
    {
        yield 'no timing' => [static fn (TaskBuilder $b): ScheduledTask => $b->build()];
        yield 'two timings' => [static fn (TaskBuilder $b): ScheduledTask => $b->daily()->hourly()->build()];
        yield 'everyMinutes not dividing 60' => [static fn (TaskBuilder $b): TaskBuilder => $b->everyMinutes(7)];
        yield 'everyMinutes zero' => [static fn (TaskBuilder $b): TaskBuilder => $b->everyMinutes(0)];
        yield 'everyHours not dividing 24' => [static fn (TaskBuilder $b): TaskBuilder => $b->everyHours(5)];
        yield 'hourlyAt 60' => [static fn (TaskBuilder $b): TaskBuilder => $b->hourlyAt(60)];
        yield 'dailyAt 25:00' => [static fn (TaskBuilder $b): TaskBuilder => $b->dailyAt('25:00')];
        yield 'dailyAt garbage' => [static fn (TaskBuilder $b): TaskBuilder => $b->dailyAt('9h')];
        yield 'weeklyOn 7' => [static fn (TaskBuilder $b): TaskBuilder => $b->weeklyOn(7)];
        yield 'monthlyOn 0' => [static fn (TaskBuilder $b): TaskBuilder => $b->monthlyOn(0)];
        yield 'every 0 s' => [static fn (TaskBuilder $b): TaskBuilder => $b->every(0)];
        yield 'every more than a year' => [static fn (TaskBuilder $b): TaskBuilder => $b->every(400 * 86_400)];
        yield 'bad cron' => [static fn (TaskBuilder $b): ScheduledTask => $b->cron('0 0 31 2 *')->build()];
        yield 'offset time zone' => [static fn (TaskBuilder $b): TaskBuilder => $b->timezone('+03:00')];
        yield 'abbreviation time zone' => [static fn (TaskBuilder $b): TaskBuilder => $b->timezone('EST')];
        yield 'unknown time zone' => [static fn (TaskBuilder $b): TaskBuilder => $b->timezone('Mars/Olympus')];
        yield 'lock 0 s' => [static fn (TaskBuilder $b): ScheduledTask => $b->everyMinute()->withoutOverlapping(0)->build()];
        yield 'lock over a day' => [static fn (TaskBuilder $b): ScheduledTask => $b->everyMinute()->withoutOverlapping(90_000)->build()];
        yield 'duplicate tenant' => [static fn (TaskBuilder $b): ScheduledTask => $b->everyMinute()->forTenants(TaskTenant::integer(1), TaskTenant::integer(1))->build()];
        yield 'control character description' => [static fn (TaskBuilder $b): ScheduledTask => $b->everyMinute()->description("line\nbreak")->build()];
        yield 'once before 1970' => [static fn (TaskBuilder $b): ScheduledTask => $b->once(new DateTimeImmutable('1969-12-31T00:00:00Z'))->build()];
    }

    #[DataProvider('invalidBuilders')]
    public function testInvalidDefinitionsAreRejectedWhenDeclared(\Closure $declare): void
    {
        $this->expectException(InvalidScheduleException::class);
        $declare(self::task());
    }

    public function testScheduleRejectsDuplicateTaskIdsAndBadZones(): void
    {
        $schedule = new Schedule();
        $schedule->call('same', static function (): void {
        })->daily();
        $schedule->call('same', static function (): void {
        })->hourly();
        try {
            $schedule->registry();
            self::fail('Duplicate task IDs must be rejected.');
        } catch (InvalidScheduleException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(InvalidScheduleException::class);
        new Schedule('Local/Time');
    }

    public function testActionsKeepPayloadOutOfDescriptions(): void
    {
        $action = TaskAction::queue('reports.build', ['api_token' => 'synthetic-secret'], 'reports', 3);
        self::assertSame('queue reports -> reports.build', $action->describe());
        self::assertStringNotContainsString('synthetic-secret', self::task()->cron('0 * * * *')->build()->trigger->describe());
    }
}
