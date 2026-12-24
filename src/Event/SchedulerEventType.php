<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Event;

enum SchedulerEventType: string
{
    case TASK_STARTED = 'scheduler.task.started';
    case TASK_COMPLETED = 'scheduler.task.completed';
    case TASK_FAILED = 'scheduler.task.failed';
    case TASK_SKIPPED = 'scheduler.task.skipped';
    case TASK_DISPATCHED = 'scheduler.task.dispatched';
    case LOCK_UNAVAILABLE = 'scheduler.lock.unavailable';
    case LOCK_LOST = 'scheduler.lock.lost';
    case OCCURRENCE_RECOVERED = 'scheduler.occurrence.recovered';
    case CLOCK_BEHIND = 'scheduler.clock.behind';
    case LEDGER_BACKPRESSURE = 'scheduler.ledger.backpressure';
    case STORE_UNAVAILABLE = 'scheduler.store.unavailable';
    case ISOLATION_BREACH = 'scheduler.isolation.breach';
    case SCHEDULER_STARTED = 'scheduler.started';
    case SCHEDULER_STOPPED = 'scheduler.stopped';
}
