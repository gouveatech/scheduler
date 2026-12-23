<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Clock;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Contract\ClockInterface;
use GouveaTech\Scheduler\Internal\Micro;

/** A clock that only moves when told to, for deterministic tests and simulations. */
final class ManualClock implements ClockInterface
{
    private DateTimeImmutable $now;

    public function __construct(DateTimeImmutable|string $now = '2026-01-01T00:00:00Z')
    {
        $this->now = self::utc($now);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function set(DateTimeImmutable|string $now): void
    {
        $this->now = self::utc($now);
    }

    public function advance(int $seconds): void
    {
        $this->now = Micro::addSeconds($this->now, $seconds);
    }

    private static function utc(DateTimeImmutable|string $now): DateTimeImmutable
    {
        $date = is_string($now) ? new DateTimeImmutable($now) : $now;

        return $date->setTimezone(new DateTimeZone('UTC'));
    }
}
