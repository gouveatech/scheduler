<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler;

use Closure;
use DateTimeZone;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Task\TaskAction;
use GouveaTech\Scheduler\Task\TaskRegistry;

/**
 * Declarative schedule definition, in code:
 *
 *     $schedule = new Schedule('America/Sao_Paulo');
 *     $schedule->handler('reports.daily', 'reports.build', ['kind' => 'daily'])->dailyAt('03:00');
 *     $schedule->call('cache.prune', fn (TaskContext $context) => $pruner->run())->everyMinutes(5);
 *     $schedule->dispatch('digest.send', 'digest.send', [], 'emails')->weekdays('08:00');
 *     $registry = $schedule->registry();
 *
 * Every definition is validated when registry() is called, before anything runs.
 */
final class Schedule
{
    private readonly DateTimeZone $zone;

    /** @var list<TaskBuilder> */
    private array $builders = [];

    public function __construct(DateTimeZone|string $timezone = 'UTC')
    {
        $this->zone = self::zone($timezone);
    }

    /** @param array<array-key, mixed> $payload */
    public function handler(string $id, string $handler, array $payload = []): TaskBuilder
    {
        return $this->builders[] = new TaskBuilder($id, TaskAction::handler($handler, $payload), $this->zone);
    }

    /** @param Closure(Execution\TaskContext): void $callback */
    public function call(string $id, Closure $callback): TaskBuilder
    {
        return $this->builders[] = new TaskBuilder($id, TaskAction::callback($callback), $this->zone);
    }

    /** @param array<array-key, mixed> $payload */
    public function dispatch(string $id, string $handler, array $payload = [], string $queue = 'default', int $priority = 0): TaskBuilder
    {
        return $this->builders[] = new TaskBuilder($id, TaskAction::queue($handler, $payload, $queue, $priority), $this->zone);
    }

    public function registry(): TaskRegistry
    {
        return new TaskRegistry(array_map(static fn (TaskBuilder $builder): Task\ScheduledTask => $builder->build(), $this->builders));
    }

    /** IANA zone names only (and UTC): offsets and abbreviations such as "+03:00" or "EST" are refused. */
    public static function zone(DateTimeZone|string $timezone): DateTimeZone
    {
        $name = $timezone instanceof DateTimeZone ? $timezone->getName() : $timezone;
        if ($name !== 'UTC' && !in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL), true)) {
            throw new InvalidScheduleException('Time zones are IANA identifiers such as UTC or America/Sao_Paulo.');
        }

        return new DateTimeZone($name);
    }
}
