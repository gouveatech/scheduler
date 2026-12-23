<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use DateTimeImmutable;
use DateTimeZone;

/**
 * When a task is due. Implementations are immutable and deterministic, and every search is bounded: no call loops
 * without limit, whatever the expression or the dates.
 */
interface TriggerInterface
{
    /** The last supported instant, 9999-12-31T23:59:59Z: no trigger returns a later occurrence. */
    public const MAX_TIMESTAMP = 253_402_300_799;

    /** The first occurrence strictly after $after, or null when there is none (ended, once, or beyond the horizon). */
    public function nextAfter(DateTimeImmutable $after): ?DateTimeImmutable;

    /** The latest occurrence at or before $at, or null when there is none. */
    public function previousAtOrBefore(DateTimeImmutable $at): ?DateTimeImmutable;

    /** Time zone used for wall-clock rules and for the returned dates. */
    public function timezone(): DateTimeZone;

    /** Short human description, safe to show: no payload or secret. */
    public function describe(): string;
}
