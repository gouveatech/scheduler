<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

/** A held lock lease. It only ever renews or releases itself: never another owner's lock. */
interface TaskLockInterface
{
    /** Extend the lease; false when it was lost (expired and possibly taken by another owner). */
    public function renew(int $seconds): bool;

    /** Release the lease; false when this owner no longer held it. */
    public function release(): bool;
}
