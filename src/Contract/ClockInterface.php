<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use DateTimeImmutable;

/** Wall clock used to decide what is due. Inject a fixed or fake clock in tests. */
interface ClockInterface
{
    public function now(): DateTimeImmutable;
}
