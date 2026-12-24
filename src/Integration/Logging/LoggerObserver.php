<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Logging;

use GouveaTech\Scheduler\Contract\SchedulerObserverInterface;
use GouveaTech\Scheduler\Event\SchedulerEvent;
use GouveaTech\Scheduler\Event\SchedulerEventType;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Logs scheduler events through any PSR-3 logger, such as gouveatech/logging. The context holds identifiers,
 * instants, counts and exception class names only: never payloads, exception messages, lock tokens or DSNs.
 */
final class LoggerObserver implements SchedulerObserverInterface
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function onSchedulerEvent(SchedulerEvent $event): void
    {
        $level = match ($event->type) {
            SchedulerEventType::TASK_STARTED, SchedulerEventType::TASK_COMPLETED, SchedulerEventType::TASK_DISPATCHED => LogLevel::INFO,
            SchedulerEventType::SCHEDULER_STARTED, SchedulerEventType::SCHEDULER_STOPPED => LogLevel::INFO,
            SchedulerEventType::TASK_SKIPPED, SchedulerEventType::OCCURRENCE_RECOVERED, SchedulerEventType::LOCK_UNAVAILABLE => LogLevel::NOTICE,
            SchedulerEventType::LOCK_LOST, SchedulerEventType::CLOCK_BEHIND, SchedulerEventType::LEDGER_BACKPRESSURE => LogLevel::WARNING,
            SchedulerEventType::TASK_FAILED, SchedulerEventType::STORE_UNAVAILABLE => LogLevel::ERROR,
            SchedulerEventType::ISOLATION_BREACH => LogLevel::CRITICAL,
        };
        $this->logger->log($level, 'Scheduler {runner}: {event} {unit}', $event->toArray());
    }
}
