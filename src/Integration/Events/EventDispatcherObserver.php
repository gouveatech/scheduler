<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Events;

use GouveaTech\Scheduler\Contract\SchedulerObserverInterface;
use GouveaTech\Scheduler\Event\SchedulerEvent;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Publishes SchedulerEvent objects through a PSR-14 dispatcher, such as gouveatech/events. */
final class EventDispatcherObserver implements SchedulerObserverInterface
{
    public function __construct(private readonly EventDispatcherInterface $dispatcher)
    {
    }

    public function onSchedulerEvent(SchedulerEvent $event): void
    {
        $this->dispatcher->dispatch($event);
    }
}
