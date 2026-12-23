<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Multitenant;

use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Scheduler\Contract\IsolationGuardInterface;
use GouveaTech\Scheduler\Exception\IsolationBreachException;

/** Requires that no tenant is active between tasks: one still active would be inherited by the next task. */
final class TenantScopeGuard implements IsolationGuardInterface
{
    public function __construct(private readonly TenantScope $scope)
    {
    }

    public function assertClean(): void
    {
        if ($this->scope->current() !== null) {
            throw new IsolationBreachException('A tenant context is still active between tasks.');
        }
    }
}
