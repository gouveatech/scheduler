<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Exception;

/** A task left a Core scope or a tenant context active; the scheduler stops instead of running the next task in it. */
class IsolationBreachException extends SchedulerException
{
}
