<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Exception;

/** A task, trigger, option or console argument is invalid. Thrown when the schedule is defined, before anything runs. */
class InvalidScheduleException extends SchedulerException
{
}
