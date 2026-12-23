<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Process;

use GouveaTech\Scheduler\Tests\Support\ProcessScenarios;
use PHPUnit\Framework\TestCase;

/** SQLite state and SQLite (PDO) locks from gouveatech/cache, shared by independent processes. */
final class SqliteLockProcessTest extends TestCase
{
    use ProcessScenarios;

    protected function backend(string $dir, string $prefix): array
    {
        return ['GTS_STATE' => 'sqlite:' . $dir . DIRECTORY_SEPARATOR . 'state.sqlite', 'GTS_LOCKS' => 'sqlite:' . $dir . DIRECTORY_SEPARATOR . 'locks.sqlite'];
    }
}
