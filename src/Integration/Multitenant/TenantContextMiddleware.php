<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Multitenant;

use Closure;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantRegistryInterface;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Scheduler\Contract\TaskMiddlewareInterface;
use GouveaTech\Scheduler\Exception\IsolationBreachException;
use GouveaTech\Scheduler\Exception\TenantUnavailableException;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Task\TaskTenant;

/**
 * Runs a per-tenant task inside that tenant's scope, after looking the tenant up again in the registry: an unknown
 * or inactive tenant fails the task before any application code runs. The previous context is restored by
 * TenantScope::run on every exit path. A tenant already active when a task starts is a leak from earlier code and
 * stops the scheduler (isolation breach); a tenant-free task never inherits one.
 */
final class TenantContextMiddleware implements TaskMiddlewareInterface
{
    public function __construct(private readonly TenantRegistryInterface $registry, private readonly TenantScope $scope)
    {
    }

    public function process(TaskContext $context, Closure $next): void
    {
        if ($this->scope->current() !== null) {
            throw new IsolationBreachException('A tenant context was already active when a task started.');
        }
        if ($context->tenant === null) {
            $next();

            return;
        }
        $id = self::tenantId($context->tenant);
        $tenant = $this->registry->findById($id);
        if ($tenant === null || !$tenant->id->equals($id)) {
            throw new TenantUnavailableException('The tenant of this task is not registered.');
        }
        if (!$tenant->isActive()) {
            throw new TenantUnavailableException('The tenant of this task is inactive.');
        }
        $this->scope->run(new TenantContext($tenant), static function () use ($next): void {
            $next();
        });
    }

    private static function tenantId(TaskTenant $tenant): TenantId
    {
        return $tenant->type === TaskTenant::INTEGER ? TenantId::fromNumericString($tenant->value) : TenantId::fromText($tenant->value);
    }
}
