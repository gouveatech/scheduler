<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Core;

use GouveaTech\Scheduler\Contract\TaskHandlerInterface;
use GouveaTech\Scheduler\Contract\TaskHandlerResolverInterface;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Exception\TaskHandlerNotFoundException;
use Psr\Container\ContainerInterface;

/**
 * Resolves handlers from a container through an explicit map of handler name → service ID. Names are never used as
 * service IDs or class names directly: an unmapped name is a failure, never a lookup.
 */
final class ContainerTaskHandlerResolver implements TaskHandlerResolverInterface
{
    /** @param array<string, string> $services handler name => service ID */
    public function __construct(private readonly ContainerInterface $container, private readonly array $services)
    {
        foreach ($services as $name => $service) {
            if (preg_match('/\A[a-z][a-z0-9_.:-]{0,127}\z/D', $name) !== 1 || $service === '') {
                throw new InvalidScheduleException('Handler map entries are a registered name and a service ID.');
            }
        }
    }

    public function resolve(string $name): TaskHandlerInterface
    {
        $service = $this->services[$name] ?? throw new TaskHandlerNotFoundException('No task handler is registered under that name.');
        $handler = $this->container->get($service);
        if (!$handler instanceof TaskHandlerInterface) {
            throw new TaskHandlerNotFoundException('A mapped task handler service is not a TaskHandlerInterface.');
        }

        return $handler;
    }
}
