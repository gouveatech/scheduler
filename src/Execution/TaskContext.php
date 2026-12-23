<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Execution;

use DateTimeImmutable;
use GouveaTech\Scheduler\Contract\TaskLockInterface;
use GouveaTech\Scheduler\Internal\Micro;
use GouveaTech\Scheduler\StopToken;
use GouveaTech\Scheduler\Task\TaskTenant;
use Throwable;

/**
 * What a running task knows about its execution. A long task cooperates with the scheduler through it: it calls
 * renewLock() before the lock lease would expire, and checks isLockLost() and stopRequested() between steps. The
 * scheduler never renews a lock behind the task's back: a task that blocks longer than its lock may run twice.
 */
final class TaskContext
{
    private bool $lockLost = false;

    /** @param array<array-key, mixed> $payload */
    public function __construct(
        public readonly string $taskId,
        public readonly string $unitKey,
        public readonly ?TaskTenant $tenant,
        public readonly DateTimeImmutable $occurrence,
        public readonly bool $manual,
        public readonly int $lateSeconds,
        public readonly array $payload,
        public readonly string $runnerId,
        private readonly TaskLockInterface $lock,
        private readonly int $lockSeconds,
        private readonly StopToken $stop,
    ) {
    }

    /**
     * Extend the lock lease by $seconds (default: the task's lock duration). Returns false when the lease was lost:
     * the task should then stop, because another instance may already be running the same work.
     */
    public function renewLock(?int $seconds = null): bool
    {
        if ($this->lockLost) {
            return false;
        }
        $seconds ??= $this->lockSeconds;
        try {
            $renewed = $seconds >= 1 && $seconds <= 86_400 && $this->lock->renew($seconds);
        } catch (Throwable) {
            $renewed = false;
        }
        if (!$renewed) {
            $this->lockLost = true;
        }

        return $renewed;
    }

    public function isLockLost(): bool
    {
        return $this->lockLost;
    }

    /** @internal set by the scheduler when releasing the lock shows it had been lost */
    public function markLockLost(): void
    {
        $this->lockLost = true;
    }

    public function stopRequested(): bool
    {
        return $this->stop->isRequested();
    }

    /**
     * A stable key for this occurrence of this unit (task and tenant): the same value every time the occurrence is
     * run again after a crash. Use it to make business effects idempotent. Manual runs get a key of their own.
     */
    public function occurrenceKey(): string
    {
        $scope = $this->manual ? 'manual' : 'planned';

        return 'gts1-' . substr(hash('sha256', 'gouveatech-scheduler/v1' . "\0" . $scope . "\0" . $this->unitKey . "\0" . Micro::of($this->occurrence)), 0, 48);
    }
}
