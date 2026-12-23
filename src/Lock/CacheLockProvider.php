<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Lock;

use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Scheduler\Contract\TaskLockInterface;
use GouveaTech\Scheduler\Contract\TaskLockProviderInterface;

/**
 * Task locks on the public gouveatech/cache lock API. The backend decides the reach: ArrayLockBackend (one process),
 * FileLockBackend (processes on one host), PdoLockBackend (SQLite: one host; MySQL: several hosts),
 * RedisLockBackend (several hosts). Every operation is owner-checked by the backend: a lease never renews or
 * releases another owner's lock. Lock owner tokens stay inside gouveatech/cache and are never exposed here.
 */
final class CacheLockProvider implements TaskLockProviderInterface
{
    public function __construct(private readonly LockManager $locks)
    {
    }

    public function acquire(string $name, int $seconds): ?TaskLockInterface
    {
        $lease = $this->locks->tryAcquire($name, $seconds);

        return $lease === null ? null : new CacheTaskLock($lease);
    }

    public function sharedAcrossProcesses(): bool
    {
        return $this->locks->capabilities()->sharedAcrossProcesses;
    }

    public function sharedAcrossHosts(): bool
    {
        return $this->locks->capabilities()->sharedAcrossHosts;
    }
}
