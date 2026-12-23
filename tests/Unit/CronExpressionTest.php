<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Unit;

use GouveaTech\Scheduler\Cron\CronExpression;
use GouveaTech\Scheduler\Exception\InvalidCronExpressionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CronExpressionTest extends TestCase
{
    public function testListsRangesStepsAndNames(): void
    {
        $cron = CronExpression::parse('0,15,30-35 */6 1-10/3 jan-mar,DEC mon-fri');

        self::assertSame([0, 15, 30, 31, 32, 33, 34, 35], $cron->minutes);
        self::assertSame([0, 6, 12, 18], $cron->hours);
        self::assertSame([1, 4, 7, 10], $cron->daysOfMonth);
        self::assertSame([1, 2, 3, 12], $cron->months);
        self::assertSame([1, 2, 3, 4, 5], $cron->daysOfWeek);
        self::assertTrue($cron->dayOfMonthRestricted);
        self::assertTrue($cron->dayOfWeekRestricted);
    }

    public function testSundayIsZeroOrSevenAndDuplicatesCollapse(): void
    {
        self::assertSame([0], CronExpression::parse('0 0 * * 7')->daysOfWeek);
        self::assertSame([0, 6], CronExpression::parse('0 0 * * 0,6,7,SUN')->daysOfWeek);
        self::assertSame([0, 1, 2, 3, 4, 5, 6], CronExpression::parse('0 0 * * 0-7')->daysOfWeek);
    }

    public function testMacros(): void
    {
        self::assertSame('0 0 1 1 *', CronExpression::parse('@yearly')->expression);
        self::assertSame('0 0 1 1 *', CronExpression::parse('@ANNUALLY')->expression);
        self::assertSame('0 0 1 * *', CronExpression::parse('@monthly')->expression);
        self::assertSame('0 0 * * 0', CronExpression::parse('@weekly')->expression);
        self::assertSame('0 0 * * *', CronExpression::parse('@daily')->expression);
        self::assertSame('0 0 * * *', CronExpression::parse('@midnight')->expression);
        self::assertSame('0 * * * *', CronExpression::parse('  @hourly ')->expression);
    }

    public function testWhitespaceIsNormalised(): void
    {
        self::assertSame('5 4 * * *', CronExpression::parse("  5\t 4  *  * *  ")->expression);
    }

    public function testDayOfMonthAndDayOfWeekSemantics(): void
    {
        // Both restricted: a day matches when EITHER field matches (POSIX/Vixie).
        $either = CronExpression::parse('0 0 13 * 5');
        self::assertTrue($either->matchesDate(2026, 3, 13, 5)); // Friday 13th
        self::assertTrue($either->matchesDate(2026, 3, 6, 5));  // any Friday
        self::assertTrue($either->matchesDate(2026, 4, 13, 1)); // any 13th
        self::assertFalse($either->matchesDate(2026, 3, 14, 6));

        // Only day of month restricted.
        $dom = CronExpression::parse('0 0 13 * *');
        self::assertTrue($dom->matchesDate(2026, 4, 13, 1));
        self::assertFalse($dom->matchesDate(2026, 3, 6, 5));

        // Only day of week restricted.
        $dow = CronExpression::parse('0 0 * * 5');
        self::assertTrue($dow->matchesDate(2026, 3, 6, 5));
        self::assertFalse($dow->matchesDate(2026, 4, 13, 1));

        // */2 counts as restricted (differs from Vixie, documented): odd days OR Mondays.
        $step = CronExpression::parse('0 0 */2 * 1');
        self::assertTrue($step->dayOfMonthRestricted);
        self::assertTrue($step->matchesDate(2026, 3, 3, 2));
        self::assertTrue($step->matchesDate(2026, 3, 2, 1));
        self::assertFalse($step->matchesDate(2026, 3, 4, 3));

        // Month always applies.
        self::assertFalse(CronExpression::parse('0 0 * 2 *')->matchesDate(2026, 3, 1, 0));
    }

    public function testTwentyNinthOfFebruaryIsAccepted(): void
    {
        self::assertSame([2], CronExpression::parse('0 0 29 2 *')->months);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidExpressions(): iterable
    {
        yield 'empty' => [''];
        yield 'four fields' => ['* * * *'];
        yield 'six fields (seconds)' => ['0 * * * * *'];
        yield 'minute 60' => ['60 * * * *'];
        yield 'hour 24' => ['0 24 * * *'];
        yield 'day 0' => ['0 0 0 * *'];
        yield 'day 32' => ['0 0 32 * *'];
        yield 'month 13' => ['0 0 1 13 *'];
        yield 'weekday 8' => ['0 0 * * 8'];
        yield 'negative' => ['-1 * * * *'];
        yield 'value/step without range' => ['5/10 * * * *'];
        yield 'wrapping range' => ['0 0 * * FRI-MON'];
        yield 'reversed numeric range' => ['30-10 * * * *'];
        yield 'step zero' => ['*/0 * * * *'];
        yield 'step too large' => ['*/61 * * * *'];
        yield 'month name in minute' => ['JAN * * * *'];
        yield 'weekday name in month' => ['0 0 1 MON *'];
        yield 'question mark' => ['0 0 ? * *'];
        yield 'L' => ['0 0 L * *'];
        yield 'W' => ['0 0 15W * *'];
        yield 'hash' => ['0 0 * * 5#3'];
        yield 'reboot' => ['@reboot'];
        yield 'unknown macro' => ['@every_5m'];
        yield 'empty list item' => ['1,,2 * * * *'];
        yield 'three digits' => ['001 * * * *'];
        yield 'never matches: 31 February' => ['0 0 31 2 *'];
        yield 'never matches: 30 February' => ['0 0 30 2 *'];
        yield 'never matches: 31 April, June' => ['0 0 31 4,6 *'];
        yield 'newline injection' => ["0 0 * * *\nrm -rf /"];
        yield 'shell metacharacters' => ['0 0 * * *; echo hi'];
        yield 'non-ASCII' => ['0 0 * * séx'];
        yield 'NUL byte' => ["0 0 * * *\0"];
        yield 'too long' => [str_repeat('1,', 200) . '1 * * * *'];
    }

    #[DataProvider('invalidExpressions')]
    public function testInvalidExpressionsAreRejectedBeforeRunning(string $expression): void
    {
        $this->expectException(InvalidCronExpressionException::class);
        CronExpression::parse($expression);
    }

    public function testTooManyListItemsAreRejected(): void
    {
        $this->expectException(InvalidCronExpressionException::class);
        CronExpression::parse(implode(',', array_fill(0, 65, '1')) . ' * * * *');
    }
}
