<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Trigger;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Contract\TriggerInterface;
use GouveaTech\Scheduler\Cron\CronExpression;
use GouveaTech\Scheduler\Time\AmbiguousTimePolicy;
use GouveaTech\Scheduler\Time\LocalTime;
use GouveaTech\Scheduler\Time\NonexistentTimePolicy;
use GouveaTech\Scheduler\Time\ZoneDay;

/**
 * Cron occurrences in the local wall-clock time of an IANA zone. Times that occur twice follow the ambiguous-time
 * policy, times that do not exist follow the nonexistent-time policy. The search walks local days, skipping months
 * and days that cannot match, and stops after HORIZON_DAYS (enough for 29 February in any century).
 */
final class CronTrigger implements TriggerInterface
{
    public const HORIZON_DAYS = 3_300;

    private readonly DateTimeZone $zone;

    /** @var array<int, ZoneDay> a few recently used days; pure cache, never part of the result */
    private array $days = [];

    public function __construct(
        public readonly CronExpression $cron,
        ?DateTimeZone $zone = null,
        public readonly AmbiguousTimePolicy $ambiguous = AmbiguousTimePolicy::FIRST,
        public readonly NonexistentTimePolicy $nonexistent = NonexistentTimePolicy::RUN_AT_TRANSITION,
    ) {
        $this->zone = $zone ?? new DateTimeZone('UTC');
    }

    public static function fromExpression(string $expression, ?DateTimeZone $zone = null): self
    {
        return new self(CronExpression::parse($expression), $zone);
    }

    public function nextAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        $limit = $after->getTimestamp();
        $day = LocalTime::dayOf(LocalTime::wallOf($limit, $this->zone));
        for ($i = 0; $i < self::HORIZON_DAYS; $i++, $day += 86_400) {
            [$year, $month] = self::ym($day);
            if (!$this->cron->matchesMonth($month)) {
                $day = (new DateTimeImmutable('@' . $day))->setTimezone(new DateTimeZone('UTC'))
                    ->modify('first day of next month')->getTimestamp() - 86_400; // the loop adds the day back
                continue;
            }
            $best = $this->bestOnDay($day, $limit, true);
            if ($best !== null) {
                return $best > self::MAX_TIMESTAMP ? null : $this->date($best);
            }
        }

        return null;
    }

    public function previousAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        $limit = min($at->getTimestamp(), self::MAX_TIMESTAMP);
        $day = LocalTime::dayOf(LocalTime::wallOf($limit, $this->zone));
        for ($i = 0; $i < self::HORIZON_DAYS; $i++, $day -= 86_400) {
            [$year, $month] = self::ym($day);
            if (!$this->cron->matchesMonth($month)) {
                $day = (new DateTimeImmutable('@' . $day))->setTimezone(new DateTimeZone('UTC'))
                    ->modify('first day of this month')->getTimestamp(); // the loop subtracts a day
                continue;
            }
            $best = $this->bestOnDay($day, $limit, false);
            if ($best !== null) {
                return $this->date($best);
            }
        }

        return null;
    }

    public function timezone(): DateTimeZone
    {
        return $this->zone;
    }

    public function describe(): string
    {
        return 'cron "' . $this->cron->expression . '" in ' . $this->zone->getName();
    }

    /** The earliest instant after $limit (or the latest at or before it) among the occurrences of local day $day. */
    private function bestOnDay(int $day, int $limit, bool $earliest): ?int
    {
        [$year, $month, $date, $weekday] = self::parts($day);
        if (!$this->cron->matchesDate($year, $month, $date, $weekday)) {
            return null;
        }
        $zoneDay = $this->days[$day] ?? null;
        if ($zoneDay === null) {
            if (count($this->days) >= 8) {
                $this->days = [];
            }
            $zoneDay = $this->days[$day] = ZoneDay::of($day, $this->zone);
        }
        $hours = $earliest ? $this->cron->hours : array_reverse($this->cron->hours);
        $minutes = $earliest ? $this->cron->minutes : array_reverse($this->cron->minutes);
        $best = null;
        foreach ($hours as $hour) {
            $hourWall = $day + $hour * 3_600;
            // Skip whole hours whose every instant is on the wrong side of $limit.
            if ($earliest ? $hourWall + 3_540 - $zoneDay->minOffset <= $limit : $hourWall - $zoneDay->maxOffset > $limit) {
                continue;
            }
            foreach ($minutes as $minute) {
                $wall = $hourWall + $minute * 60;
                if ($earliest ? $wall - $zoneDay->minOffset <= $limit : $wall - $zoneDay->maxOffset > $limit) {
                    continue;
                }
                // Later (earlier) wall times cannot beat $best once even the extreme offset cannot.
                if ($best !== null && ($earliest ? $wall - $zoneDay->maxOffset > $best : $wall - $zoneDay->minOffset < $best)) {
                    return $best;
                }
                foreach ($zoneDay->resolve($wall, $this->ambiguous, $this->nonexistent) as $instant) {
                    if (($earliest ? $instant > $limit : $instant <= $limit)
                        && ($best === null || ($earliest ? $instant < $best : $instant > $best))) {
                        $best = $instant;
                    }
                }
            }
        }

        return $best;
    }

    private function date(int $instant): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $instant))->setTimezone($this->zone);
    }

    /** @return array{int, int} */
    private static function ym(int $day): array
    {
        return [(int) gmdate('Y', $day), (int) gmdate('n', $day)];
    }

    /** @return array{int, int, int, int} year, month, day, weekday (0 = Sunday) */
    private static function parts(int $day): array
    {
        return [(int) gmdate('Y', $day), (int) gmdate('n', $day), (int) gmdate('j', $day), (int) gmdate('w', $day)];
    }
}
