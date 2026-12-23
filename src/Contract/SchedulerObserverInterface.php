<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use GouveaTech\Scheduler\Event\SchedulerEvent;

/** Receives structured scheduler events. An observer that throws is counted and ignored. */
interface SchedulerObserverInterface
{
    public function onSchedulerEvent(SchedulerEvent $event): void;
}
