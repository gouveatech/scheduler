<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Lock;

use GouveaTech\Cache\Lock\LockLease;
use GouveaTech\Scheduler\Contract\TaskLockInterface;

/** @internal A gouveatech/cache lease. Renewal and release are checked against the owner token by the backend. */
final class CacheTaskLock implements TaskLockInterface
{
    public function __construct(private readonly LockLease $lease)
    {
    }

    public function renew(int $seconds): bool
    {
        return $this->lease->renew($seconds);
    }

    public function release(): bool
    {
        return $this->lease->release();
    }
}
