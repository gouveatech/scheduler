<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use GouveaTech\Scheduler\Exception\IsolationBreachException;

/** Checked after every task: a context left active by a task must not leak into the next one. */
interface IsolationGuardInterface
{
    /** @throws IsolationBreachException */
    public function assertClean(): void;
}
