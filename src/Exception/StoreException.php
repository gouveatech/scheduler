<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Exception;

/** The state or history store failed. The message never contains SQL, parameters or server text. */
class StoreException extends SchedulerException
{
}
