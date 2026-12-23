<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Trigger;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Contract\TriggerInterface;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;

/**
 * Every N seconds of absolute time from an anchor: anchor, anchor + N, anchor + 2N... Daylight saving changes do
 * not move it, because it does not use wall-clock time. Seconds are whole: the anchor's fraction is dropped.
 */
final class IntervalTrigger implements TriggerInterface
{
    public const MAX_SECONDS = 31_622_400; // 366 days

    private readonly int $anchor;
    private readonly DateTimeZone $zone;

    public function __construct(public readonly int $seconds, DateTimeImmutable $anchor, ?DateTimeZone $zone = null)
    {
        if ($seconds < 1 || $seconds > self::MAX_SECONDS) {
            throw new InvalidScheduleException('An interval is 1 second to 366 days.');
        }
        if ($anchor->getTimestamp() < 0 || $anchor->getTimestamp() > self::MAX_TIMESTAMP) {
            throw new InvalidScheduleException('An interval anchor is between 1970 and 9999.');
        }
        $this->anchor = $anchor->getTimestamp();
        $this->zone = $zone ?? new DateTimeZone('UTC');
    }

    public function nextAfter(DateTimeImmutable $after): ?DateTimeImmutable
    {
        $t = $after->getTimestamp();
        $next = $t < $this->anchor ? $this->anchor : $this->anchor + (intdiv($t - $this->anchor, $this->seconds) + 1) * $this->seconds;

        return $next > self::MAX_TIMESTAMP ? null : $this->date($next);
    }

    public function previousAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable
    {
        $t = $at->getTimestamp();
        if ($t < $this->anchor) {
            return null;
        }

        return $this->date($this->anchor + intdiv($t - $this->anchor, $this->seconds) * $this->seconds);
    }

    public function timezone(): DateTimeZone
    {
        return $this->zone;
    }

    public function describe(): string
    {
        return 'every ' . $this->seconds . ' s from ' . $this->date($this->anchor)->format(DATE_ATOM);
    }

    private function date(int $instant): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $instant))->setTimezone($this->zone);
    }
}
