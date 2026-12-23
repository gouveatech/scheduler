<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Signal;

use GouveaTech\Scheduler\Contract\SignalHandlerInterface;
use GouveaTech\Scheduler\StopToken;

/** No operating-system integration; stop through the token itself or the --stop-file of scheduler:work. */
final class NullSignalHandler implements SignalHandlerInterface
{
    public function install(StopToken $token): void
    {
    }

    public function uninstall(): void
    {
    }

    public function describe(): string
    {
        return 'none (use --stop-file to stop this process)';
    }
}
