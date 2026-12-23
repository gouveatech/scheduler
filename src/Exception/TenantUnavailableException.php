<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Exception;

/** The tenant of a task is unknown or inactive: the task fails before any application code runs. */
final class TenantUnavailableException extends SchedulerException
{
}
