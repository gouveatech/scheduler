<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Time;

/**
 * What a wall-clock schedule does with a local time that does not exist, when clocks go forward at the start of
 * daylight saving time (for example 02:30 on the second Sunday of March in America/New_York).
 */
enum NonexistentTimePolicy: string
{
    /** Run once at the instant the clocks go forward (03:00 local in the example). Default. */
    case RUN_AT_TRANSITION = 'run-at-transition';
    /** Do not run: that day has no such time. */
    case SKIP = 'skip';
}
