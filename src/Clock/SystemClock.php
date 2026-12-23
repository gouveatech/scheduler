<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Clock;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Scheduler\Contract\ClockInterface;

/** The operating system clock, in UTC. It can jump forward or back: see the clock-change rules in ARCHITECTURE.md. */
final class SystemClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
