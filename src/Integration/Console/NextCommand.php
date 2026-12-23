<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Console;

use Closure;
use GouveaTech\Console\CommandDefinition;
use GouveaTech\Console\CommandInterface;
use GouveaTech\Console\InputInterface;
use GouveaTech\Console\OptionDefinition;
use GouveaTech\Console\OutputChannel;
use GouveaTech\Console\OutputFormatter;
use GouveaTech\Console\OutputInterface;
use GouveaTech\Console\ValueType;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerExitCode;

/** scheduler:next: the next occurrences of one task or of all tasks, in each task's time zone. */
final class NextCommand implements CommandInterface
{
    /** @param Closure(): Scheduler $scheduler */
    public function __construct(private readonly Closure $scheduler)
    {
    }

    public static function definition(): CommandDefinition
    {
        return new CommandDefinition('scheduler:next', 'Show the next occurrences of the tasks.', [], [
            new OptionDefinition('task', ValueType::STRING, description: 'Only this task.'),
            new OptionDefinition('count', ValueType::INTEGER, description: 'Occurrences per task, 1 to 100 (default 5, or 1 for all tasks).'),
            new OptionDefinition('from', ValueType::STRING, description: 'Start after this ISO 8601 instant instead of now.'),
        ]);
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $taskId = ConsoleArguments::taskId($input);
            $count = ConsoleArguments::integer($input, 'count', $taskId === null ? 1 : 5, 1, 100);
            $from = ConsoleArguments::instant($input, 'from');
            $scheduler = ($this->scheduler)();
            $tasks = $taskId === null ? $scheduler->registry()->all() : [$scheduler->registry()->require($taskId)];
            $rows = [];
            foreach ($tasks as $task) {
                $zone = $task->trigger->timezone();
                $runs = $scheduler->nextRuns($task->id, $count, $from);
                if ($runs === []) {
                    $rows[] = [$task->id, 'none', $zone->getName()];
                }
                foreach ($runs as $run) {
                    $rows[] = [$task->id, Format::date($run, $zone), $zone->getName()];
                }
            }
        } catch (InvalidScheduleException $invalid) {
            $output->writeLine($invalid->getMessage(), OutputChannel::STDERR);

            return SchedulerExitCode::USAGE;
        }
        $output->writeLine($rows === [] ? 'No task is scheduled.' : OutputFormatter::table(['task', 'next run', 'time zone'], $rows));

        return SchedulerExitCode::OK;
    }
}
