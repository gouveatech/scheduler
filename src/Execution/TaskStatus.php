<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Execution;

enum TaskStatus: string
{
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    /** Handed to the queue; the queue's own retry policy applies from there. */
    case DISPATCHED = 'dispatched';
    /** Not run on purpose: the occurrence was missed beyond the policy limits. */
    case SKIPPED = 'skipped';
    /** Another owner held the lock, or the lock backend failed. Not run. */
    case LOCK_UNAVAILABLE = 'lock_unavailable';
}
