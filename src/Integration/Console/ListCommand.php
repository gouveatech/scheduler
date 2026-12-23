<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Console;

use Closure;
use GouveaTech\Console\CommandDefinition;
use GouveaTech\Console\CommandInterface;
use GouveaTech\Console\InputInterface;
use GouveaTech\Console\OutputFormatter;
use GouveaTech\Console\OutputInterface;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerExitCode;

/** scheduler:list: the declared tasks. Payloads are never shown. */
final class ListCommand implements CommandInterface
{
    /** @param Closure(): Scheduler $scheduler */
    public function __construct(private readonly Closure $scheduler)
    {
    }

    public static function definition(): CommandDefinition
    {
        return new CommandDefinition('scheduler:list', 'List the scheduled tasks.');
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $rows = [];
        foreach (($this->scheduler)()->registry()->all() as $task) {
            $rows[] = [
                $task->id,
                $task->trigger->describe(),
                $task->action->describe(),
                $task->tenants === [] ? '-' : (string) count($task->tenants),
                $task->preventOverlap ? 'no' : 'yes',
                $task->missedRunPolicy()->describe(),
                $task->enabled ? 'yes' : 'no',
            ];
        }
        $output->writeLine($rows === [] ? 'No task is scheduled.' : OutputFormatter::table(['task', 'when', 'action', 'tenants', 'overlap', 'missed runs', 'enabled'], $rows));

        return SchedulerExitCode::OK;
    }
}
