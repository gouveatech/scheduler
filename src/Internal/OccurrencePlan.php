<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Internal;

use DateTimeImmutable;

/** @internal What one tick should do for one unit. */
final class OccurrencePlan
{
    /** @param list<DateTimeImmutable> $run oldest first */
    public function __construct(
        public readonly array $run = [],
        public readonly int $skippedCount = 0,
        public readonly bool $skippedCapped = false,
        public readonly ?DateTimeImmutable $skippedFrom = null,
        public readonly ?DateTimeImmutable $skippedUntil = null,
        public readonly bool $clockBehind = false,
        public readonly bool $morePending = false,
        /** @var list<DateTimeImmutable> */
        public readonly array $skippedOccurrences = [],
    ) {
    }
}
