<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Time;

/**
 * What a wall-clock schedule does with a local time that happens twice, when clocks go back at the end of daylight
 * saving time (for example 01:30 on the first Sunday of November in America/New_York).
 */
enum AmbiguousTimePolicy: string
{
    /** Run once, at the first of the two instants (the one before the clocks go back). Default. */
    case FIRST = 'first';
    /** Run once, at the second instant (after the clocks went back). */
    case LAST = 'last';
    /** Run at both instants. */
    case BOTH = 'both';
}
