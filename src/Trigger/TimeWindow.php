<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Trigger;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Time\AmbiguousTimePolicy;
use GouveaTech\Scheduler\Time\LocalTime;
use GouveaTech\Scheduler\Time\NonexistentTimePolicy;
use GouveaTech\Scheduler\Time\ZoneDay;

/**
 * A daily local-time window [start, end) in a zone, for example 09:00-18:00. When end is earlier than start the
 * window crosses midnight (22:00-06:00). Start and end are compared with the local time of an instant, minute
 * precision, so a window keeps its local meaning across daylight saving changes.
 */
final class TimeWindow
{
    public readonly int $start;
    public readonly int $end;

    public function __construct(string $start, string $end, public readonly DateTimeZone $zone)
    {
        $this->start = self::minutes($start);
        $this->end = self::minutes($end);
        if ($this->start === $this->end) {
            throw new InvalidScheduleException('A time window needs different start and end times.');
        }
    }

    public function contains(DateTimeImmutable $instant): bool
    {
        $wall = LocalTime::wallOf($instant->getTimestamp(), $this->zone);
        $minute = intdiv($wall - LocalTime::dayOf($wall), 60);

        return $this->start < $this->end
            ? $minute >= $this->start && $minute < $this->end
            : $minute >= $this->start || $minute < $this->end;
    }

    /** The first instant strictly after $after at which the window opens. */
    public function nextOpening(DateTimeImmutable $after): DateTimeImmutable
    {
        $limit = $after->getTimestamp();
        $day = LocalTime::dayOf(LocalTime::wallOf($limit, $this->zone));
        for ($i = 0; $i < 3; $i++, $day += 86_400) {
            foreach (ZoneDay::of($day, $this->zone)->resolve($day + $this->start * 60, AmbiguousTimePolicy::FIRST, NonexistentTimePolicy::RUN_AT_TRANSITION) as $instant) {
                if ($instant > $limit) {
                    return new DateTimeImmutable('@' . $instant);
                }
            }
        }

        return new DateTimeImmutable('@' . ($limit + 86_400)); // unreachable for real zones; keeps progress
    }

    /** The last instant strictly before $before at which the window closes. */
    public function previousClosing(DateTimeImmutable $before): DateTimeImmutable
    {
        $limit = $before->getTimestamp();
        $day = LocalTime::dayOf(LocalTime::wallOf($limit, $this->zone));
        for ($i = 0; $i < 3; $i++, $day -= 86_400) {
            $instants = ZoneDay::of($day, $this->zone)->resolve($day + $this->end * 60, AmbiguousTimePolicy::LAST, NonexistentTimePolicy::RUN_AT_TRANSITION);
            foreach (array_reverse($instants) as $instant) {
                if ($instant < $limit) {
                    return new DateTimeImmutable('@' . $instant);
                }
            }
        }

        return new DateTimeImmutable('@' . ($limit - 86_400));
    }

    public function describe(): string
    {
        return sprintf('%02d:%02d-%02d:%02d', intdiv($this->start, 60), $this->start % 60, intdiv($this->end, 60), $this->end % 60);
    }

    private static function minutes(string $time): int
    {
        if (preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])\z/D', $time, $match) !== 1) {
            throw new InvalidScheduleException('Window times use 24-hour HH:MM.');
        }

        return (int) $match[1] * 60 + (int) $match[2];
    }
}
