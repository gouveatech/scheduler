<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Exception;

/** A task names a handler that is not registered. */
class TaskHandlerNotFoundException extends SchedulerException
{
}
