<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use GouveaTech\Scheduler\Exception\TaskHandlerNotFoundException;

/** Maps a registered handler name to its handler. Names never come from persisted data. */
interface TaskHandlerResolverInterface
{
    /** @throws TaskHandlerNotFoundException */
    public function resolve(string $name): TaskHandlerInterface;
}
