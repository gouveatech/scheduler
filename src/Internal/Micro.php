<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Internal;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Exception\StoreException;

/** @internal Instants as integer microseconds since the Unix epoch: the storage format, free of time zones. */
final class Micro
{
    public static function of(DateTimeImmutable $instant): int
    {
        return $instant->getTimestamp() * 1_000_000 + (int) $instant->format('u');
    }

    public static function toDate(int $micro, ?DateTimeZone $zone = null): DateTimeImmutable
    {
        $seconds = intdiv($micro, 1_000_000);
        $fraction = $micro % 1_000_000;
        if ($fraction < 0) {
            $seconds--;
            $fraction += 1_000_000;
        }
        $date = DateTimeImmutable::createFromFormat('U.u', sprintf('%d.%06d', $seconds, $fraction), new DateTimeZone('UTC'));
        if ($date === false) {
            throw new StoreException('A stored instant is out of range.');
        }

        return $date->setTimezone($zone ?? new DateTimeZone('UTC'));
    }

    public static function addSeconds(DateTimeImmutable $instant, int $seconds): DateTimeImmutable
    {
        return self::toDate(self::of($instant) + $seconds * 1_000_000, $instant->getTimezone());
    }

    public static function minusOne(DateTimeImmutable $instant): DateTimeImmutable
    {
        return self::toDate(self::of($instant) - 1, $instant->getTimezone());
    }
}
