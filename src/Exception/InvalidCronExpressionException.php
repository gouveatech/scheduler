<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Exception;

/** A cron expression is outside the documented five-field dialect, or can never match. */
class InvalidCronExpressionException extends InvalidScheduleException
{
}
