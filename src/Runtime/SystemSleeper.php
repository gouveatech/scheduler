<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Runtime;

use GouveaTech\Scheduler\Contract\SleeperInterface;
use GouveaTech\Scheduler\StopToken;

/** Sleeps in slices of at most 100 ms, so a stop request (from a signal handler, for example) ends the wait early. */
final class SystemSleeper implements SleeperInterface
{
    public function sleep(int $milliseconds, StopToken $token): void
    {
        $deadline = hrtime(true) + max(0, $milliseconds) * 1_000_000;
        while (!$token->isRequested()) {
            $left = intdiv($deadline - hrtime(true), 1_000);
            if ($left <= 0) {
                return;
            }
            usleep(min($left, 100_000));
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
        }
    }
}
