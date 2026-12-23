<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Support;

use DateTimeImmutable;
use GouveaTech\Cache\Contract\ClockInterface;

/** Lease clock of gouveatech/cache that a test moves by hand. */
final class CacheClock implements ClockInterface
{
    public function __construct(public DateTimeImmutable $now = new DateTimeImmutable('2026-03-01T12:00:00Z'))
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds');
    }
}
