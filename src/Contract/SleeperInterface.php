<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Contract;

use GouveaTech\Scheduler\StopToken;

/** Waits between ticks of scheduler:work; must return early when the stop token is requested. */
interface SleeperInterface
{
    public function sleep(int $milliseconds, StopToken $token): void;
}
