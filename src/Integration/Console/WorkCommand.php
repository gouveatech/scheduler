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
use GouveaTech\Scheduler\Contract\SignalHandlerInterface;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Exception\IsolationBreachException;
use GouveaTech\Scheduler\Execution\TaskStatus;
use GouveaTech\Scheduler\Runtime\SystemSleeper;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerExitCode;
use GouveaTech\Scheduler\Signal\NativeSignalHandler;
use GouveaTech\Scheduler\StopToken;

/**
 * scheduler:work: the persistent loop. SIGTERM, SIGINT and SIGQUIT (ext-pcntl), or Ctrl+C and Ctrl+Break on a
 * Windows console, request a cooperative stop: the running task finishes and no new task starts. --stop-file
 * stops it from another process on any platform.
 */
final class WorkCommand implements CommandInterface
{
    /**
     * @param Closure(): Scheduler $scheduler
     * @param (Closure(): SignalHandlerInterface)|null $signals
     */
    public function __construct(private readonly Closure $scheduler, private readonly ?Closure $signals = null)
    {
    }

    public static function definition(): CommandDefinition
    {
        return new CommandDefinition('scheduler:work', 'Run the scheduler loop until stopped.', [], [
            new OptionDefinition('max-ticks', ValueType::INTEGER, description: 'Stop after this many ticks.'),
            new OptionDefinition('stop-file', ValueType::STRING, description: 'Stop as soon as this file exists.'),
        ]);
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $maxTicks = $input->option('max-ticks') === null ? null : ConsoleArguments::integer($input, 'max-ticks', 1, 1, 100_000_000);
            $stopFile = ConsoleArguments::path($input, 'stop-file');
            $scheduler = ($this->scheduler)();
        } catch (InvalidScheduleException $invalid) {
            $output->writeLine($invalid->getMessage(), OutputChannel::STDERR);

            return SchedulerExitCode::USAGE;
        }
        $token = $stopFile === null ? new StopToken() : StopToken::withStopFile($stopFile);
        $signals = $this->signals === null ? NativeSignalHandler::forPlatform() : ($this->signals)();
        $sleeper = new SystemSleeper();
        if ($token->isRequested()) {
            $output->writeLine('The stop file already exists: not starting.', OutputChannel::STDERR);

            return SchedulerExitCode::OK;
        }
        $output->writeLine('Scheduler ' . $scheduler->options()->runnerId . ' working; signals: ' . $signals->describe() . '.');
        $signals->install($token);
        try {
            $report = $scheduler->work($token, $sleeper, $maxTicks);
        } catch (IsolationBreachException $breach) {
            $output->writeLine($breach->getMessage(), OutputChannel::STDERR);

            return SchedulerExitCode::ISOLATION_BREACH;
        } finally {
            $signals->uninstall();
        }
        $output->writeLine(sprintf(
            'Stopped (%s) after %d tick(s): %d succeeded, %d failed, %d dispatched, %d skipped, %d lock unavailable, %d store failure(s).',
            $report->stopReason,
            $report->ticks,
            $report->total(TaskStatus::SUCCEEDED),
            $report->total(TaskStatus::FAILED),
            $report->total(TaskStatus::DISPATCHED),
            $report->total(TaskStatus::SKIPPED),
            $report->total(TaskStatus::LOCK_UNAVAILABLE),
            $report->storeFailures,
        ));

        return SchedulerExitCode::OK;
    }
}
