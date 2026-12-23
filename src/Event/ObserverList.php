<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Event;

use GouveaTech\Scheduler\Contract\SchedulerObserverInterface;
use Throwable;

/** @internal Notifies every observer; an observer that throws never breaks scheduling and is only counted. */
final class ObserverList
{
    private int $failures = 0;

    /** @param list<SchedulerObserverInterface> $observers */
    public function __construct(private readonly array $observers)
    {
    }

    public function notify(SchedulerEvent $event): void
    {
        foreach ($this->observers as $observer) {
            try {
                $observer->onSchedulerEvent($event);
            } catch (Throwable) {
                $this->failures++;
            }
        }
    }

    public function failures(): int
    {
        return $this->failures;
    }
}
