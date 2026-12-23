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
use GouveaTech\Scheduler\Exception\StoreException;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerExitCode;

/** scheduler:pause and scheduler:resume: store a pause flag for a task, or one of its tenants. */
final class PauseCommand implements CommandInterface
{
    /** @param Closure(): Scheduler $scheduler */
    public function __construct(private readonly Closure $scheduler, private readonly bool $pause)
    {
    }

    public static function definition(bool $pause): CommandDefinition
    {
        return new CommandDefinition($pause ? 'scheduler:pause' : 'scheduler:resume', $pause ? 'Pause a task.' : 'Resume a paused task.', [], [
            new OptionDefinition('task', ValueType::STRING, required: true, description: 'The task.'),
            new OptionDefinition('tenant', ValueType::STRING, description: 'Only this tenant, as i:<integer> or t:<text>.'),
        ]);
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $taskId = ConsoleArguments::taskId($input, true) ?? throw new InvalidScheduleException('--task is required.');
            $tenant = ConsoleArguments::tenant($input);
            $scheduler = ($this->scheduler)();
            $units = $this->pause ? $scheduler->pause($taskId, $tenant) : $scheduler->resume($taskId, $tenant);
        } catch (InvalidScheduleException $invalid) {
            $output->writeLine($invalid->getMessage(), OutputChannel::STDERR);

            return SchedulerExitCode::USAGE;
        } catch (StoreException $store) {
            $output->writeLine($store->getMessage(), OutputChannel::STDERR);

            return SchedulerExitCode::STORE_UNAVAILABLE;
        }
        $output->writeLine(($this->pause ? 'Paused ' : 'Resumed ') . $units . ' unit(s) of ' . $taskId . '.');

        return SchedulerExitCode::OK;
    }
}
