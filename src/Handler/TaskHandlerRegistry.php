<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Handler;

use Closure;
use GouveaTech\Scheduler\Contract\TaskHandlerInterface;
use GouveaTech\Scheduler\Contract\TaskHandlerResolverInterface;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Exception\TaskHandlerNotFoundException;

/**
 * Explicit name → handler map, built in code. A handler is an instance or a factory closure called on first use.
 * Names are never turned into class names: an unknown name is a failure, not a lookup.
 */
final class TaskHandlerRegistry implements TaskHandlerResolverInterface
{
    /** @var array<string, TaskHandlerInterface|Closure(): object> */
    private array $handlers = [];

    /** @param TaskHandlerInterface|Closure(): object $handler a handler, or a factory called once on first use */
    public function register(string $name, TaskHandlerInterface|Closure $handler): self
    {
        if (preg_match('/\A[a-z][a-z0-9_.:-]{0,127}\z/D', $name) !== 1) {
            throw new InvalidScheduleException('Handler names are lowercase registered identifiers (a-z, 0-9, _ . : -).');
        }
        if (isset($this->handlers[$name])) {
            throw new InvalidScheduleException('Handler ' . $name . ' is registered twice.');
        }
        $this->handlers[$name] = $handler;

        return $this;
    }

    public function has(string $name): bool
    {
        return isset($this->handlers[$name]);
    }

    public function resolve(string $name): TaskHandlerInterface
    {
        $handler = $this->handlers[$name] ?? throw new TaskHandlerNotFoundException('No task handler is registered under that name.');
        if ($handler instanceof Closure) {
            $handler = $handler();
            if (!$handler instanceof TaskHandlerInterface) {
                throw new TaskHandlerNotFoundException('A task handler factory did not return a TaskHandlerInterface.');
            }
            $this->handlers[$name] = $handler;
        }

        return $handler;
    }
}
