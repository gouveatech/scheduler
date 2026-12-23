<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

use DateTimeImmutable;
use GouveaTech\Scheduler\Task\TaskUnit;

/** An occurrence the next tick would run, as seen now. Another instance may run it first. */
final class DueOccurrence
{
    public function __construct(
        public readonly TaskUnit $unit,
        public readonly DateTimeImmutable $occurrence,
    ) {
    }
}
