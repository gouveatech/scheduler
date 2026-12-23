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
use GouveaTech\Scheduler\Exception\StoreException;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerExitCode;

/** scheduler:status: per unit, the last execution and the next occurrence; with --history, the latest records. */
final class StatusCommand implements CommandInterface
{
    /** @param Closure(): Scheduler $scheduler */
    public function __construct(private readonly Closure $scheduler)
    {
    }

    public static function definition(): CommandDefinition
    {
        return new CommandDefinition('scheduler:status', 'Show the last and next run of each task.', [], [
            new OptionDefinition('history', ValueType::INTEGER, description: 'Also show this many latest history records (1 to 1000).'),
        ]);
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $history = $input->option('history') === null ? 0 : ConsoleArguments::integer($input, 'history', 20, 1, 1_000);
            $scheduler = ($this->scheduler)();
            $rows = [];
            foreach ($scheduler->status() as $status) {
                $zone = $status->unit->task->trigger->timezone();
                $last = $status->lastRun;
                $rows[] = [
                    $status->unit->key,
                    $status->unit->task->enabled ? ($status->paused ? 'paused' : 'active') : 'disabled',
                    $last === null ? '-' : $last->status->value,
                    $last === null ? '-' : Format::date($last->finishedAt, $zone),
                    $last === null ? '-' : $last->durationMilliseconds() . ' ms',
                    Format::date($status->nextRun, $zone),
                ];
            }
            $records = $history > 0 ? $scheduler->history(null, $history) : [];
            $guarantees = $scheduler->guarantees();
        } catch (InvalidScheduleException $invalid) {
            $output->writeLine($invalid->getMessage(), OutputChannel::STDERR);

            return SchedulerExitCode::USAGE;
        } catch (StoreException $store) {
            $output->writeLine($store->getMessage(), OutputChannel::STDERR);

            return SchedulerExitCode::STORE_UNAVAILABLE;
        }
        $output->writeLine(sprintf(
            'State: %s. History: %s. Locks: %s.',
            $guarantees['state_shared'] ? 'shared' : 'in memory, this process only',
            $guarantees['history_shared'] ? 'shared' : 'in memory, this process only',
            $guarantees['locks_across_hosts'] ? 'across hosts' : ($guarantees['locks_across_processes'] ? 'across processes of this host' : 'this process only'),
        ));
        $output->writeLine($rows === [] ? 'No task is scheduled.' : OutputFormatter::table(['unit', 'state', 'last result', 'last finished', 'duration', 'next run'], $rows));
        foreach ($records as $record) {
            $output->writeLine(Format::record($record));
        }

        return SchedulerExitCode::OK;
    }
}
