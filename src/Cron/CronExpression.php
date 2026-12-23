<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Cron;

use GouveaTech\Scheduler\Exception\InvalidCronExpressionException;

/**
 * A validated five-field cron expression: minute, hour, day of month, month, day of week.
 *
 * Dialect (nothing else is accepted):
 * - each field is a comma-separated list of items; an item is `*`, `*`/step, a value, a range `a-b` or `a-b`/step;
 * - minute 0-59, hour 0-23, day of month 1-31, month 1-12 or JAN-DEC, day of week 0-7 or SUN-SAT (0 and 7 are
 *   Sunday); names are case-insensitive and allowed in ranges; ranges never wrap (`FRI-MON` is invalid);
 * - macros `@yearly`, `@annually`, `@monthly`, `@weekly`, `@daily`, `@midnight`, `@hourly`;
 * - no seconds field, no `?`, `L`, `W`, `#`, `@reboot` or year field.
 *
 * Day of month and day of week: a field is unrestricted only when it is exactly `*`. When both are restricted a day
 * matches if EITHER matches (POSIX and Vixie cron behaviour); otherwise only the restricted one applies. Unlike
 * Vixie cron, `*` followed by a step (for example `*`/2) counts as restricted.
 *
 * Expressions that can never match (`0 0 31 2 *`, `0 0 30 2 *`) are rejected. `0 0 29 2 *` is accepted and runs in
 * leap years only.
 */
final class CronExpression
{
    private const MACROS = [
        '@yearly' => '0 0 1 1 *',
        '@annually' => '0 0 1 1 *',
        '@monthly' => '0 0 1 * *',
        '@weekly' => '0 0 * * 0',
        '@daily' => '0 0 * * *',
        '@midnight' => '0 0 * * *',
        '@hourly' => '0 * * * *',
    ];
    private const MONTHS = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8,
        'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];
    private const DAYS = ['SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6];
    private const MAX_DAYS = [1 => 31, 2 => 29, 3 => 31, 4 => 30, 5 => 31, 6 => 30, 7 => 31, 8 => 31, 9 => 30, 10 => 31, 11 => 30, 12 => 31];

    /**
     * @param non-empty-list<int> $minutes
     * @param non-empty-list<int> $hours
     * @param non-empty-list<int> $daysOfMonth
     * @param non-empty-list<int> $months
     * @param non-empty-list<int> $daysOfWeek
     */
    private function __construct(
        public readonly string $expression,
        public readonly array $minutes,
        public readonly array $hours,
        public readonly array $daysOfMonth,
        public readonly array $months,
        public readonly array $daysOfWeek,
        public readonly bool $dayOfMonthRestricted,
        public readonly bool $dayOfWeekRestricted,
    ) {
    }

    public static function parse(string $expression): self
    {
        if (strlen($expression) > 256 || preg_match('/\A[\t\x20-\x7E]+\z/D', $expression) !== 1) {
            throw new InvalidCronExpressionException('A cron expression is 1 to 256 printable ASCII characters (spaces or tabs between fields).');
        }
        $normalized = trim((string) preg_replace('/\s+/', ' ', $expression));
        if (str_starts_with($normalized, '@')) {
            $macro = strtolower($normalized);
            if (!isset(self::MACROS[$macro])) {
                throw new InvalidCronExpressionException('Unknown cron macro; supported: ' . implode(', ', array_keys(self::MACROS)) . '.');
            }
            $normalized = self::MACROS[$macro];
        }
        $fields = explode(' ', $normalized);
        if (count($fields) !== 5) {
            throw new InvalidCronExpressionException('A cron expression has exactly five fields: minute hour day-of-month month day-of-week.');
        }
        [$minute, $hour, $dom, $month, $dow] = $fields;
        $weekdays = array_values(array_unique(array_map(static fn (int $day): int => $day % 7, self::field($dow, 'day of week', 0, 7, self::DAYS))));
        sort($weekdays);
        $cron = new self(
            $normalized,
            self::field($minute, 'minute', 0, 59, []),
            self::field($hour, 'hour', 0, 23, []),
            self::field($dom, 'day of month', 1, 31, []),
            self::field($month, 'month', 1, 12, self::MONTHS),
            $weekdays,
            $dom !== '*',
            $dow !== '*',
        );
        if ($cron->dayOfMonthRestricted && !$cron->dayOfWeekRestricted) {
            $possible = false;
            foreach ($cron->months as $m) {
                if ($cron->daysOfMonth[0] <= self::MAX_DAYS[$m]) {
                    $possible = true;
                    break;
                }
            }
            if (!$possible) {
                throw new InvalidCronExpressionException('The cron expression can never match: no selected month has the selected day.');
            }
        }

        return $cron;
    }

    public function matchesDate(int $year, int $month, int $day, int $dayOfWeek): bool
    {
        if (!in_array($month, $this->months, true)) {
            return false;
        }
        $domMatch = in_array($day, $this->daysOfMonth, true);
        $dowMatch = in_array($dayOfWeek, $this->daysOfWeek, true);
        if ($this->dayOfMonthRestricted && $this->dayOfWeekRestricted) {
            return $domMatch || $dowMatch;
        }
        if ($this->dayOfMonthRestricted) {
            return $domMatch;
        }

        return !$this->dayOfWeekRestricted || $dowMatch;
    }

    public function matchesMonth(int $month): bool
    {
        return in_array($month, $this->months, true);
    }

    /**
     * @param array<string, int> $names
     * @return non-empty-list<int>
     */
    private static function field(string $text, string $label, int $min, int $max, array $names): array
    {
        $items = explode(',', $text);
        if (count($items) > 64) {
            throw new InvalidCronExpressionException('The ' . $label . ' field has more than 64 items.');
        }
        $values = [];
        foreach ($items as $item) {
            if (preg_match('/\A(\*|[A-Za-z0-9]+(?:-[A-Za-z0-9]+)?)(?:\/([0-9]+))?\z/D', $item, $match) !== 1) {
                throw new InvalidCronExpressionException('Invalid ' . $label . ' item: use *, */n, a value, a-b or a-b/n.');
            }
            $step = isset($match[2]) ? self::number($match[2], $label) : 1;
            if ($match[1] === '*') {
                [$from, $to] = [$min, $max];
            } elseif (str_contains($match[1], '-')) {
                [$a, $b] = explode('-', $match[1], 2);
                [$from, $to] = [self::value($a, $label, $min, $max, $names), self::value($b, $label, $min, $max, $names)];
                if ($from > $to) {
                    throw new InvalidCronExpressionException('A ' . $label . ' range must not wrap around: write a-b with a <= b.');
                }
            } else {
                if (isset($match[2])) {
                    throw new InvalidCronExpressionException('A step needs * or a range in the ' . $label . ' field (a/n is not supported).');
                }
                $from = $to = self::value($match[1], $label, $min, $max, $names);
            }
            if ($step < 1 || $step > $max - $min + 1) {
                throw new InvalidCronExpressionException('The ' . $label . ' step must be between 1 and ' . ($max - $min + 1) . '.');
            }
            for ($value = $from; $value <= $to; $value += $step) {
                $values[$value] = $value;
            }
        }
        sort($values);
        if ($values === []) {
            throw new InvalidCronExpressionException('The ' . $label . ' field matches no value.');
        }

        return $values;
    }

    /** @param array<string, int> $names */
    private static function value(string $text, string $label, int $min, int $max, array $names): int
    {
        $upper = strtoupper($text);
        if (isset($names[$upper])) {
            return $names[$upper];
        }
        $value = self::number($text, $label);
        if ($value < $min || $value > $max) {
            throw new InvalidCronExpressionException('The ' . $label . ' value must be between ' . $min . ' and ' . $max . '.');
        }

        return $value;
    }

    private static function number(string $text, string $label): int
    {
        if (preg_match('/\A[0-9]{1,2}\z/D', $text) !== 1) {
            throw new InvalidCronExpressionException('The ' . $label . ' field contains an invalid value.');
        }

        return (int) $text;
    }
}
