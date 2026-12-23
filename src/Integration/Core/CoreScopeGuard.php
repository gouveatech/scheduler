<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Core;

use GouveaTech\Core\Container\Container;
use GouveaTech\Scheduler\Contract\IsolationGuardInterface;
use GouveaTech\Scheduler\Exception\IsolationBreachException;

/**
 * Requires that a task leaves no Core execution scope open. $expectedScopes is the depth the scheduler itself runs
 * at: 0 when it runs outside any scope, 1 inside a console command scope, and so on.
 */
final class CoreScopeGuard implements IsolationGuardInterface
{
    public function __construct(private readonly Container $container, private readonly int $expectedScopes = 0)
    {
    }

    public function assertClean(): void
    {
        if ($this->container->activeScopeCount() > $this->expectedScopes) {
            throw new IsolationBreachException('A Core execution scope is still open after a task.');
        }
    }
}
