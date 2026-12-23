<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Contract\TriggerInterface;
use GouveaTech\Scheduler\Cron\CronExpression;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Task\MissedRunPolicy;
use GouveaTech\Scheduler\Task\ScheduledTask;
use GouveaTech\Scheduler\Task\TaskAction;
use GouveaTech\Scheduler\Task\TaskTenant;
use GouveaTech\Scheduler\Time\AmbiguousTimePolicy;
use GouveaTech\Scheduler\Time\NonexistentTimePolicy;
use GouveaTech\Scheduler\Trigger\BoundedTrigger;
use GouveaTech\Scheduler\Trigger\CronTrigger;
use GouveaTech\Scheduler\Trigger\IntervalTrigger;
use GouveaTech\Scheduler\Trigger\OnceTrigger;
use GouveaTech\Scheduler\Trigger\TimeWindow;
use GouveaTech\Scheduler\Trigger\WindowedTrigger;

/**
 * Fluent definition of one task. Exactly one timing method (cron, everyMinute, dailyAt, every, once...) must be
 * called. Wall-clock timings (all cron-based ones) use the task's time zone; every() uses absolute time.
 */
final class TaskBuilder
{
    private const DIVISORS_OF_60 = [1, 2, 3, 4, 5, 6, 10, 12, 15, 20, 30];
    private const DIVISORS_OF_24 = [1, 2, 3, 4, 6, 8, 12];

    private ?string $cron = null;
    private ?int $interval = null;
    private ?DateTimeImmutable $anchor = null;
    private ?DateTimeImmutable $once = null;
    private int $timings = 0;
    /** @var array{string, string}|null */
    private ?array $window = null;
    private ?DateTimeImmutable $startsAt = null;
    private ?DateTimeImmutable $endsAt = null;
    private AmbiguousTimePolicy $ambiguous = AmbiguousTimePolicy::FIRST;
    private NonexistentTimePolicy $nonexistent = NonexistentTimePolicy::RUN_AT_TRANSITION;
    private bool $preventOverlap = true;
    private int $lockSeconds = 300;
    private ?MissedRunPolicy $missed = null;
    /** @var list<TaskTenant> */
    private array $tenants = [];
    private bool $enabled = true;
    private string $description = '';

    public function __construct(private readonly string $id, private readonly TaskAction $action, private DateTimeZone $zone)
    {
    }

    public function cron(string $expression): self
    {
        CronExpression::parse($expression);

        return $this->timing($expression);
    }

    public function everyMinute(): self
    {
        return $this->timing('* * * * *');
    }

    /** Every N minutes of each hour (N divides 60: at :00, :N, :2N...). Use every() for other periods. */
    public function everyMinutes(int $minutes): self
    {
        if (!in_array($minutes, self::DIVISORS_OF_60, true)) {
            throw new InvalidScheduleException('everyMinutes() takes a divisor of 60; use every(seconds) for other periods.');
        }

        return $this->timing($minutes === 1 ? '* * * * *' : '*/' . $minutes . ' * * * *');
    }

    public function hourly(): self
    {
        return $this->hourlyAt(0);
    }

    public function hourlyAt(int $minute): self
    {
        if ($minute < 0 || $minute > 59) {
            throw new InvalidScheduleException('The minute is 0 to 59.');
        }

        return $this->timing($minute . ' * * * *');
    }

    /** Every N hours of each day (N divides 24), at minute $minute. */
    public function everyHours(int $hours, int $minute = 0): self
    {
        if (!in_array($hours, self::DIVISORS_OF_24, true) || $minute < 0 || $minute > 59) {
            throw new InvalidScheduleException('everyHours() takes a divisor of 24 and a minute 0 to 59.');
        }

        return $this->timing($minute . ' ' . ($hours === 1 ? '*' : '*/' . $hours) . ' * * *');
    }

    public function daily(): self
    {
        return $this->dailyAt('00:00');
    }

    public function dailyAt(string $time): self
    {
        [$hour, $minute] = self::time($time);

        return $this->timing($minute . ' ' . $hour . ' * * *');
    }

    /** Monday to Friday at $time. */
    public function weekdays(string $time = '00:00'): self
    {
        [$hour, $minute] = self::time($time);

        return $this->timing($minute . ' ' . $hour . ' * * 1-5');
    }

    /** Saturday and Sunday at $time. */
    public function weekends(string $time = '00:00'): self
    {
        [$hour, $minute] = self::time($time);

        return $this->timing($minute . ' ' . $hour . ' * * 0,6');
    }

    public function weekly(): self
    {
        return $this->weeklyOn(0, '00:00');
    }

    /** On day of week $day (0 = Sunday ... 6 = Saturday) at $time. */
    public function weeklyOn(int $day, string $time = '00:00'): self
    {
        if ($day < 0 || $day > 6) {
            throw new InvalidScheduleException('The day of week is 0 (Sunday) to 6 (Saturday).');
        }
        [$hour, $minute] = self::time($time);

        return $this->timing($minute . ' ' . $hour . ' * * ' . $day);
    }

    public function monthly(): self
    {
        return $this->monthlyOn(1, '00:00');
    }

    /** On day $day of the month at $time. Months without that day (31 in April, 30 in February) are skipped. */
    public function monthlyOn(int $day, string $time = '00:00'): self
    {
        if ($day < 1 || $day > 31) {
            throw new InvalidScheduleException('The day of month is 1 to 31.');
        }
        [$hour, $minute] = self::time($time);

        return $this->timing($minute . ' ' . $hour . ' ' . $day . ' * *');
    }

    /**
     * Every $seconds of absolute time, aligned on $anchor (default: the Unix epoch, so every instance of the
     * application computes the same occurrences). Daylight saving changes do not shift it.
     */
    public function every(int $seconds, ?DateTimeImmutable $anchor = null): self
    {
        if ($seconds < 1 || $seconds > IntervalTrigger::MAX_SECONDS) {
            throw new InvalidScheduleException('An interval is 1 second to 366 days.');
        }
        $this->interval = $seconds;
        $this->anchor = $anchor ?? new DateTimeImmutable('@0');

        return $this->timing(null);
    }

    public function once(DateTimeImmutable $at): self
    {
        $this->once = $at;

        return $this->timing(null);
    }

    /** Only run inside the daily local window [start, end), for example between('09:00', '18:00'). */
    public function between(string $start, string $end): self
    {
        $this->window = [$start, $end];

        return $this;
    }

    public function startsAt(DateTimeImmutable $at): self
    {
        $this->startsAt = $at;

        return $this;
    }

    public function endsAt(DateTimeImmutable $at): self
    {
        $this->endsAt = $at;

        return $this;
    }

    public function timezone(DateTimeZone|string $timezone): self
    {
        $this->zone = Schedule::zone($timezone);

        return $this;
    }

    public function onAmbiguousTime(AmbiguousTimePolicy $policy): self
    {
        $this->ambiguous = $policy;

        return $this;
    }

    public function onNonexistentTime(NonexistentTimePolicy $policy): self
    {
        $this->nonexistent = $policy;

        return $this;
    }

    /** Hold one lock per task for the whole run: a run never overlaps another run of the same task (default). */
    public function withoutOverlapping(int $lockSeconds = 300): self
    {
        $this->preventOverlap = true;
        $this->lockSeconds = $lockSeconds;

        return $this;
    }

    /** Lock each occurrence only: runs of different occurrences may overlap, one occurrence still runs once per lock. */
    public function allowOverlapping(int $lockSeconds = 300): self
    {
        $this->preventOverlap = false;
        $this->lockSeconds = $lockSeconds;

        return $this;
    }

    public function missedRuns(MissedRunPolicy $policy): self
    {
        $this->missed = $policy;

        return $this;
    }

    public function forTenants(TaskTenant ...$tenants): self
    {
        $this->tenants = array_values($tenants);

        return $this;
    }

    public function enabled(bool $enabled = true): self
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function disabled(): self
    {
        return $this->enabled(false);
    }

    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function build(): ScheduledTask
    {
        if ($this->timings !== 1) {
            throw new InvalidScheduleException('Task ' . $this->id . ' needs exactly one timing (cron, dailyAt, every, once...).');
        }
        if ($this->cron !== null) {
            $trigger = new CronTrigger(CronExpression::parse($this->cron), $this->zone, $this->ambiguous, $this->nonexistent);
        } elseif ($this->interval !== null && $this->anchor !== null) {
            $trigger = new IntervalTrigger($this->interval, $this->anchor, $this->zone);
        } elseif ($this->once !== null) {
            $trigger = new OnceTrigger($this->once, $this->zone);
        } else {
            throw new InvalidScheduleException('Task ' . $this->id . ' has no timing.');
        }
        if ($this->window !== null) {
            $trigger = new WindowedTrigger($trigger, new TimeWindow($this->window[0], $this->window[1], $this->zone));
        }
        if ($this->startsAt !== null || $this->endsAt !== null) {
            $trigger = new BoundedTrigger($trigger, $this->startsAt, $this->endsAt);
        }

        return new ScheduledTask($this->id, $trigger, $this->action, $this->tenants, $this->preventOverlap, $this->lockSeconds,
            $this->missed, $this->enabled, $this->description);
    }

    private function timing(?string $cron): self
    {
        $this->cron = $cron ?? $this->cron;
        $this->timings++;

        return $this;
    }

    /** @return array{int, int} */
    private static function time(string $time): array
    {
        if (preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])\z/D', $time, $match) !== 1) {
            throw new InvalidScheduleException('Times use 24-hour HH:MM.');
        }

        return [(int) $match[1], (int) $match[2]];
    }
}
