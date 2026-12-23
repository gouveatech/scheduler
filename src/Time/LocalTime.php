<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Time;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Wall-clock helpers. A "wall" value is a local date and time encoded as seconds as if it were UTC (the gmmktime of
 * the local fields); ZoneDay maps it to instants using the zone's real transitions.
 *
 * @internal
 */
final class LocalTime
{
    public static function offsetAt(int $instant, DateTimeZone $zone): int
    {
        return $zone->getOffset(new DateTimeImmutable('@' . $instant));
    }

    public static function wallOf(int $instant, DateTimeZone $zone): int
    {
        return $instant + self::offsetAt($instant, $zone);
    }

    /** Midnight (wall) of the local day containing wall time $wall. */
    public static function dayOf(int $wall): int
    {
        return $wall - (($wall % 86_400) + 86_400) % 86_400;
    }

    /** @return list<int> */
    public static function resolve(int $wall, DateTimeZone $zone, AmbiguousTimePolicy $ambiguous, NonexistentTimePolicy $nonexistent): array
    {
        return ZoneDay::of(self::dayOf($wall), $zone)->resolve($wall, $ambiguous, $nonexistent);
    }
}
