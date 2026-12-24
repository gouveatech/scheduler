<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Console;

use Closure;
use GouveaTech\Console\CommandDefinition;
use GouveaTech\Console\CommandInterface;
use GouveaTech\Console\InputInterface;
use GouveaTech\Console\OptionDefinition;
use GouveaTech\Console\OutputChannel;
use GouveaTech\Console\OutputInterface;
use GouveaTech\Console\ValueType;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Exception\IsolationBreachException;
use GouveaTech\Scheduler\Exception\StoreException;
use GouveaTech\Scheduler\Execution\TaskStatus;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerExitCode;

/** scheduler:run: one tick (run what is due, for cron), or one task now with --task. */
final class RunCommand implements CommandInterface
{
    /** @param Closure(): Scheduler $scheduler */
    public function __construct(private readonly Closure $scheduler)
    {
    }

    public static function definition(): CommandDefinition
    {
        return new CommandDefinition('scheduler:run', 'Run the due tasks once (call it every minute from cron), or one task now.', [], [
            new OptionDefinition('task', ValueType::STRING, description: 'Run this task now, outside its schedule.'),
            new OptionDefinition('tenant', ValueType::STRING, description: 'With --task: the tenant, as i:<integer> or t:<text>.'),
        ]);
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $taskId = ConsoleArguments::taskId($input);
            $tenant = ConsoleArguments::tenant($input);
            if ($tenant !== null && $taskId === null) {
                throw new InvalidScheduleException('--tenant needs --task.');
            }
            $scheduler = ($this->scheduler)();
            if ($taskId !== null) {
                $record = $scheduler->runNow($taskId, $tenant);
                $output->writeLine(Format::record($record));

                return match ($record->status) {
                    TaskStatus::SUCCEEDED, TaskStatus::DISPATCHED => SchedulerExitCode::OK,
                    TaskStatus::LOCK_UNAVAILABLE => $record->errorClass === null ? SchedulerExitCode::LOCKED : SchedulerExitCode::TASK_FAILED,
                    default => SchedulerExitCode::TASK_FAILED,
                };
            }
            $report = $scheduler->runDue();
        } catch (InvalidScheduleException $invalid) {
            $output->writeLine($invalid->getMessage(), OutputChannel::STDERR);

            return SchedulerExitCode::USAGE;
        } catch (StoreException $store) {
            $output->writeLine($store->getMessage(), OutputChannel::STDERR);

            return SchedulerExitCode::STORE_UNAVAILABLE;
        } catch (IsolationBreachException $breach) {
            $output->writeLine($breach->getMessage(), OutputChannel::STDERR);

            return SchedulerExitCode::ISOLATION_BREACH;
        }
        foreach ($report->records as $record) {
            $output->writeLine(Format::record($record));
        }
        foreach ($report->ledgerHeld as $unitKey) {
            $output->writeLine('Held back: ' . $unitKey . ' waits behind an earlier occurrence that is still unresolved (locked elsewhere).', OutputChannel::STDERR);
        }
        if ($report->records === [] && $report->ledgerHeld === []) {
            $output->writeLine('Nothing due.');
        }

        return $report->hasFailures() ? SchedulerExitCode::TASK_FAILED : SchedulerExitCode::OK;
    }
}
