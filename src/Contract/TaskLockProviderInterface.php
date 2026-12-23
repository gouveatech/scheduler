<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

/** Creates task locks. CacheLockProvider uses the public gouveatech/cache LockManager. */
interface TaskLockProviderInterface
{
    /** Try once, without waiting; null when another owner holds the lock. */
    /** @phpstan-impure takes a lock: the answer depends on every other owner */
    public function acquire(string $name, int $seconds): ?TaskLockInterface;

    /** True when locks are visible to other processes (file, PDO, Redis), false for an in-memory backend. */
    public function sharedAcrossProcesses(): bool;

    /** True when locks are visible to other hosts (MySQL, Redis). */
    public function sharedAcrossHosts(): bool;
}
