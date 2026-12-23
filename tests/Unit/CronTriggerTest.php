<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Cron\CronExpression;
use GouveaTech\Scheduler\Time\AmbiguousTimePolicy;
use GouveaTech\Scheduler\Time\NonexistentTimePolicy;
use GouveaTech\Scheduler\Trigger\CronTrigger;
use PHPUnit\Framework\TestCase;

/** Calendar limits, leap years and daylight saving, checked against the zone transition table of PHP's tzdata. */
final class CronTriggerTest extends TestCase
{
    private static function trigger(
        string $expression,
        string $zone = 'UTC',
        AmbiguousTimePolicy $ambiguous = AmbiguousTimePolicy::FIRST,
        NonexistentTimePolicy $nonexistent = NonexistentTimePolicy::RUN_AT_TRANSITION,
    ): CronTrigger {
        return new CronTrigger(CronExpression::parse($expression), new DateTimeZone($zone), $ambiguous, $nonexistent);
    }

    private static function utc(string $instant): DateTimeImmutable
    {
        return new DateTimeImmutable($instant, new DateTimeZone('UTC'));
    }

    private static function assertInstant(string $expectedUtc, ?DateTimeImmutable $actual): void
    {
        self::assertNotNull($actual);
        self::assertSame($expectedUtc, $actual->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
    }

    /**
     * @return list<string>
     */
    private static function sequence(CronTrigger $trigger, string $fromUtc, int $count): array
    {
        $out = [];
        $cursor = self::utc($fromUtc);
        for ($i = 0; $i < $count; $i++) {
            $cursor = $trigger->nextAfter($cursor);
            self::assertNotNull($cursor);
            $out[] = $cursor->setTimezone(new DateTimeZone('UTC'))->format('H:i');
        }

        return $out;
    }

    public function testNextIsStrictAndPreviousIsInclusive(): void
    {
        $trigger = self::trigger('0 12 * * *');
        self::assertInstant('2026-03-02T12:00:00Z', $trigger->nextAfter(self::utc('2026-03-01T12:00:00Z')));
        self::assertInstant('2026-03-01T12:00:00Z', $trigger->nextAfter(self::utc('2026-03-01T11:59:59Z')));
        self::assertInstant('2026-03-01T12:00:00Z', $trigger->previousAtOrBefore(self::utc('2026-03-01T12:00:00Z')));
        self::assertInstant('2026-02-28T12:00:00Z', $trigger->previousAtOrBefore(self::utc('2026-03-01T11:59:59Z')));
    }

    public function testResultsAreInTheTriggerZone(): void
    {
        $next = self::trigger('0 9 * * *', 'America/Sao_Paulo')->nextAfter(self::utc('2026-03-01T00:00:00Z'));
        self::assertNotNull($next);
        self::assertSame('America/Sao_Paulo', $next->getTimezone()->getName());
        self::assertSame('2026-03-01 09:00 -03:00', $next->format('Y-m-d H:i P'));
    }

    public function testMonthAndYearBoundaries(): void
    {
        self::assertInstant('2026-05-31T00:00:00Z', self::trigger('0 0 31 * *')->nextAfter(self::utc('2026-04-01T00:00:00Z')));
        self::assertInstant('2027-12-31T23:59:00Z', self::trigger('59 23 31 12 *')->nextAfter(self::utc('2026-12-31T23:59:00Z')));
        self::assertInstant('2027-01-01T00:00:00Z', self::trigger('0 0 1 * *')->nextAfter(self::utc('2026-12-15T10:00:00Z')));
        self::assertInstant('2026-12-31T23:59:00Z', self::trigger('59 23 * * *')->previousAtOrBefore(self::utc('2027-01-01T00:00:00Z')));
        self::assertInstant('2026-03-31T00:00:00Z', self::trigger('0 0 31 * *')->previousAtOrBefore(self::utc('2026-04-30T00:00:00Z')));
        self::assertInstant('2026-03-01T00:00:00Z', self::trigger('0 0 1 3 *')->nextAfter(self::utc('2026-02-28T23:59:59Z')));
    }

    public function testLeapYears(): void
    {
        $leap = self::trigger('0 0 29 2 *');
        self::assertInstant('2028-02-29T00:00:00Z', $leap->nextAfter(self::utc('2026-01-01T00:00:00Z')));
        self::assertInstant('2024-02-29T00:00:00Z', $leap->previousAtOrBefore(self::utc('2026-01-01T00:00:00Z')));
        // 2100 is not a leap year: the next 29 February after 2096 is in 2104, eight years later, inside the horizon.
        self::assertInstant('2104-02-29T00:00:00Z', $leap->nextAfter(self::utc('2096-03-01T00:00:00Z')));
        self::assertInstant('2096-02-29T00:00:00Z', $leap->previousAtOrBefore(self::utc('2104-02-28T00:00:00Z')));
        // Last day of February in a leap year and in a common year.
        self::assertInstant('2028-02-29T00:00:00Z', self::trigger('0 0 * 2 *')->previousAtOrBefore(self::utc('2028-03-01T00:00:00Z')));
        self::assertInstant('2026-02-28T00:00:00Z', self::trigger('0 0 * 2 *')->previousAtOrBefore(self::utc('2026-03-01T00:00:00Z')));
    }

    public function testDayOfMonthOrDayOfWeek(): void
    {
        // "13th or any Friday": the first match after 1 March 2026 is Friday 6 March.
        self::assertInstant('2026-03-06T00:00:00Z', self::trigger('0 0 13 * 5')->nextAfter(self::utc('2026-03-01T00:00:00Z')));
        self::assertInstant('2026-03-13T00:00:00Z', self::trigger('0 0 13 * 5')->nextAfter(self::utc('2026-03-12T00:00:00Z')));
        // Weekdays at 08:00, over a weekend.
        self::assertInstant('2026-03-09T08:00:00Z', self::trigger('0 8 * * MON-FRI')->nextAfter(self::utc('2026-03-06T08:00:00Z')));
    }

    public function testNewYorkSpringForwardRunsAtTheTransitionByDefault(): void
    {
        // 2026-03-08 02:00 EST -> 03:00 EDT: 02:30 does not exist.
        $trigger = self::trigger('30 2 * * *', 'America/New_York');
        self::assertInstant('2026-03-08T07:00:00Z', $trigger->nextAfter(self::utc('2026-03-07T12:00:00Z')));
        self::assertInstant('2026-03-09T06:30:00Z', $trigger->nextAfter(self::utc('2026-03-08T07:00:00Z')));
        self::assertInstant('2026-03-08T07:00:00Z', $trigger->previousAtOrBefore(self::utc('2026-03-09T00:00:00Z')));
    }

    public function testNewYorkSpringForwardCanSkip(): void
    {
        $trigger = self::trigger('30 2 * * *', 'America/New_York', nonexistent: NonexistentTimePolicy::SKIP);
        self::assertInstant('2026-03-09T06:30:00Z', $trigger->nextAfter(self::utc('2026-03-07T12:00:00Z')));
        self::assertInstant('2026-03-07T07:30:00Z', $trigger->previousAtOrBefore(self::utc('2026-03-09T00:00:00Z')));
    }

    public function testNewYorkSpringForwardNeverRunsTwiceForCollapsedTimes(): void
    {
        // 02:00 and 02:30 both fall in the gap and map to 03:00 EDT, which also matches by itself: one run.
        self::assertSame(['06:30', '07:00', '07:30', '08:00'], self::sequence(self::trigger('*/30 * * * *', 'America/New_York'), '2026-03-08T06:00:00Z', 4));
    }

    public function testNewYorkFallBackPolicies(): void
    {
        // 2026-11-01 02:00 EDT -> 01:00 EST: 01:30 happens twice (05:30Z EDT and 06:30Z EST).
        $from = self::utc('2026-10-31T12:00:00Z');
        self::assertInstant('2026-11-01T05:30:00Z', self::trigger('30 1 * * *', 'America/New_York')->nextAfter($from));
        self::assertInstant('2026-11-01T06:30:00Z', self::trigger('30 1 * * *', 'America/New_York', AmbiguousTimePolicy::LAST)->nextAfter($from));

        $both = self::trigger('30 1 * * *', 'America/New_York', AmbiguousTimePolicy::BOTH);
        self::assertInstant('2026-11-01T05:30:00Z', $both->nextAfter($from));
        self::assertInstant('2026-11-01T06:30:00Z', $both->nextAfter(self::utc('2026-11-01T05:30:00Z')));
        self::assertInstant('2026-11-02T06:30:00Z', $both->nextAfter(self::utc('2026-11-01T06:30:00Z')));
        self::assertInstant('2026-11-01T06:30:00Z', $both->previousAtOrBefore(self::utc('2026-11-01T12:00:00Z')));
        self::assertInstant('2026-11-01T05:30:00Z', $both->previousAtOrBefore(self::utc('2026-11-01T06:29:59Z')));
    }

    public function testFallBackWithFrequentTasks(): void
    {
        // FIRST runs the repeated hour once; BOTH follows absolute time through it.
        self::assertSame(['05:15', '05:30', '05:45', '07:00'], self::sequence(self::trigger('*/15 * * * *', 'America/New_York'), '2026-11-01T05:00:00Z', 4));
        self::assertSame(['05:45', '06:00', '06:15', '06:30', '06:45', '07:00'], self::sequence(
            self::trigger('*/15 * * * *', 'America/New_York', AmbiguousTimePolicy::BOTH),
            '2026-11-01T05:30:00Z',
            6,
        ));
        self::assertSame(['06:00', '06:15', '06:30', '06:45', '07:00'], self::sequence(
            self::trigger('*/15 * * * *', 'America/New_York', AmbiguousTimePolicy::LAST),
            '2026-11-01T04:50:00Z',
            5,
        ));
    }

    public function testLondon(): void
    {
        // 2026-03-29 01:00 GMT -> 02:00 BST; 2026-10-25 02:00 BST -> 01:00 GMT.
        self::assertInstant('2026-03-29T01:00:00Z', self::trigger('30 1 * * *', 'Europe/London')->nextAfter(self::utc('2026-03-28T12:00:00Z')));
        self::assertInstant('2026-10-25T00:30:00Z', self::trigger('30 1 * * *', 'Europe/London')->nextAfter(self::utc('2026-10-24T12:00:00Z')));
        self::assertInstant('2026-10-25T01:30:00Z', self::trigger('30 1 * * *', 'Europe/London', AmbiguousTimePolicy::LAST)->nextAfter(self::utc('2026-10-24T12:00:00Z')));
        // Times outside the transition are unaffected on transition days.
        self::assertInstant('2026-03-29T08:00:00Z', self::trigger('0 9 * * *', 'Europe/London')->nextAfter(self::utc('2026-03-29T00:00:00Z')));
    }

    public function testLordHoweHalfHourTransitions(): void
    {
        // 2026-04-05 02:00 (+11) -> 01:30 (+10:30): 01:30-02:00 repeats.
        self::assertInstant('2026-04-04T14:45:00Z', self::trigger('45 1 * * *', 'Australia/Lord_Howe')->nextAfter(self::utc('2026-04-04T00:00:00Z')));
        self::assertInstant('2026-04-04T15:15:00Z', self::trigger('45 1 * * *', 'Australia/Lord_Howe', AmbiguousTimePolicy::LAST)->nextAfter(self::utc('2026-04-04T00:00:00Z')));
        // 01:15 happens once, before the repeated half hour.
        self::assertInstant('2026-04-04T14:15:00Z', self::trigger('15 1 * * *', 'Australia/Lord_Howe', AmbiguousTimePolicy::BOTH)->nextAfter(self::utc('2026-04-04T00:00:00Z')));
        self::assertInstant('2026-04-05T14:45:00Z', self::trigger('15 1 * * *', 'Australia/Lord_Howe', AmbiguousTimePolicy::BOTH)->nextAfter(self::utc('2026-04-04T14:15:00Z')));
        // 2026-10-04 02:00 (+10:30) -> 02:30 (+11): 02:15 does not exist.
        self::assertInstant('2026-10-03T15:30:00Z', self::trigger('15 2 * * *', 'Australia/Lord_Howe')->nextAfter(self::utc('2026-10-03T00:00:00Z')));
        self::assertInstant('2026-10-04T15:15:00Z', self::trigger('15 2 * * *', 'Australia/Lord_Howe', nonexistent: NonexistentTimePolicy::SKIP)->nextAfter(self::utc('2026-10-03T00:00:00Z')));
    }

    public function testSantiagoMidnightTransitions(): void
    {
        // 2026-09-06 00:00 (-04) -> 01:00 (-03): midnight does not exist that day.
        self::assertInstant('2026-09-06T04:00:00Z', self::trigger('0 0 * * *', 'America/Santiago')->nextAfter(self::utc('2026-09-05T12:00:00Z')));
        self::assertInstant('2026-09-07T03:00:00Z', self::trigger('0 0 * * *', 'America/Santiago', nonexistent: NonexistentTimePolicy::SKIP)->nextAfter(self::utc('2026-09-05T12:00:00Z')));
        // 2026-04-05 00:00 (-03) -> 2026-04-04 23:00 (-04): 23:30 on 4 April happens twice.
        self::assertInstant('2026-04-05T02:30:00Z', self::trigger('30 23 * * *', 'America/Santiago')->nextAfter(self::utc('2026-04-04T12:00:00Z')));
        self::assertInstant('2026-04-05T03:30:00Z', self::trigger('30 23 * * *', 'America/Santiago', AmbiguousTimePolicy::LAST)->nextAfter(self::utc('2026-04-04T12:00:00Z')));
    }

    public function testFractionalOffsetWithoutDaylightSaving(): void
    {
        self::assertInstant('2026-03-01T03:15:00Z', self::trigger('0 9 * * *', 'Asia/Kathmandu')->nextAfter(self::utc('2026-03-01T00:00:00Z')));
    }

    public function testFixedOffsetZoneObjectResolvesWithoutTransitions(): void
    {
        $trigger = new CronTrigger(CronExpression::parse('0 9 * * *'), new DateTimeZone('+05:30'));
        self::assertInstant('2026-03-01T03:30:00Z', $trigger->nextAfter(self::utc('2026-03-01T00:00:00Z')));
    }

    public function testMonthSkippingPreservesYearsBelowOneHundred(): void
    {
        $trigger = self::trigger('@yearly');
        self::assertInstant('0002-01-01T00:00:00Z', $trigger->nextAfter(self::utc('0001-01-01T00:00:00Z')));
        self::assertInstant('0001-01-01T00:00:00Z', $trigger->previousAtOrBefore(self::utc('0001-06-01T00:00:00Z')));
    }

    public function testPreviousOccurrenceStopsAtTheSupportedYearLimit(): void
    {
        $at = self::utc('9999-12-31T23:59:59Z')->modify('+2 days');
        self::assertInstant('9999-01-01T00:00:00Z', self::trigger('@yearly')->previousAtOrBefore($at));
    }

    public function testSearchesAreBoundedAndFast(): void
    {
        $trigger = self::trigger('*/7 1-3 * * *', 'America/New_York', AmbiguousTimePolicy::BOTH);
        $cursor = self::utc('2026-10-30T00:00:00Z');
        $start = hrtime(true);
        for ($i = 0; $i < 1_000; $i++) {
            $next = $trigger->nextAfter($cursor);
            self::assertNotNull($next);
            self::assertGreaterThan($cursor, $next);
            $cursor = $next;
        }
        self::assertLessThan(10.0, (hrtime(true) - $start) / 1e9);

        // An expression that matches only in leap years, searched from the furthest point: still answers.
        $leap = self::trigger('0 0 29 2 *', 'Pacific/Auckland');
        self::assertNotNull($leap->nextAfter(self::utc('2096-03-01T00:00:00Z')));
        self::assertNull($leap->nextAfter(self::utc('9999-01-01T00:00:00Z')));
    }

    public function testDescriptionNamesExpressionAndZone(): void
    {
        $description = self::trigger('0 9 * * 1-5', 'America/Sao_Paulo')->describe();
        self::assertStringContainsString('0 9 * * 1-5', $description);
        self::assertStringContainsString('America/Sao_Paulo', $description);
    }
}
