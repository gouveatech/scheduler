<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Integration\Console;

use Closure;
use GouveaTech\Console\CommandInterface;
use GouveaTech\Console\CommandRegistry;
use GouveaTech\Scheduler\Contract\SignalHandlerInterface;
use GouveaTech\Scheduler\Scheduler;

/**
 * Registers scheduler:run, scheduler:work, scheduler:list, scheduler:next, scheduler:status, scheduler:pause and
 * scheduler:resume. The scheduler is built lazily by the application's own factory: commands never read task
 * definitions, handler names or code from the command line or from storage.
 */
final class SchedulerCommands
{
    private function __construct()
    {
    }

    /**
     * @param Closure(): Scheduler $scheduler
     * @param (Closure(): SignalHandlerInterface)|null $signals defaults to NativeSignalHandler::forPlatform()
     */
    public static function register(CommandRegistry $registry, Closure $scheduler, ?Closure $signals = null): CommandRegistry
    {
        $registry->register(RunCommand::definition(), static fn (): CommandInterface => new RunCommand($scheduler));
        $registry->register(WorkCommand::definition(), static fn (): CommandInterface => new WorkCommand($scheduler, $signals));
        $registry->register(ListCommand::definition(), static fn (): CommandInterface => new ListCommand($scheduler));
        $registry->register(NextCommand::definition(), static fn (): CommandInterface => new NextCommand($scheduler));
        $registry->register(StatusCommand::definition(), static fn (): CommandInterface => new StatusCommand($scheduler));
        $registry->register(PauseCommand::definition(true), static fn (): CommandInterface => new PauseCommand($scheduler, true));
        $registry->register(PauseCommand::definition(false), static fn (): CommandInterface => new PauseCommand($scheduler, false));

        return $registry;
    }
}
