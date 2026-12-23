<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

/** Process exit codes of the scheduler console commands (sysexits-style where one fits). */
final class SchedulerExitCode
{
    public const OK = 0;
    /** scheduler:run: at least one task failed, or a lock could not be taken because the lock backend failed. */
    public const TASK_FAILED = 1;
    /** scheduler:run --task: the task is already running elsewhere (its overlap lock is held) (EX_TEMPFAIL). */
    public const LOCKED = 75;
    /** Invalid arguments (EX_USAGE). */
    public const USAGE = 64;
    /** The state store or history could not be read or written (EX_UNAVAILABLE). */
    public const STORE_UNAVAILABLE = 69;
    /** A task left a tenant or Core scope active: the process stops before running anything else (EX_SOFTWARE). */
    public const ISOLATION_BREACH = 70;
}
