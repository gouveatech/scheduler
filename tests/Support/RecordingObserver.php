<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Support;

use GouveaTech\Scheduler\Contract\SchedulerObserverInterface;
use GouveaTech\Scheduler\Event\SchedulerEvent;
use GouveaTech\Scheduler\Event\SchedulerEventType;

final class RecordingObserver implements SchedulerObserverInterface
{
    /** @var list<SchedulerEvent> */
    public array $events = [];

    public function onSchedulerEvent(SchedulerEvent $event): void
    {
        $this->events[] = $event;
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_map(static fn (SchedulerEvent $event): string => $event->type->value, $this->events);
    }

    public function count(SchedulerEventType $type): int
    {
        return count(array_filter($this->events, static fn (SchedulerEvent $event): bool => $event->type === $type));
    }
}
