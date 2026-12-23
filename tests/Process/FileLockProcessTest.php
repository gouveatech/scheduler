<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Process;

use GouveaTech\Scheduler\Tests\Support\ProcessScenarios;
use PHPUnit\Framework\TestCase;

/** SQLite state shared by independent processes, with file locks (one host). */
final class FileLockProcessTest extends TestCase
{
    use ProcessScenarios;

    protected function backend(string $dir, string $prefix): array
    {
        return ['GTS_STATE' => 'sqlite:' . $dir . DIRECTORY_SEPARATOR . 'state.sqlite', 'GTS_LOCKS' => 'file:' . $dir . DIRECTORY_SEPARATOR . 'locks'];
    }
}
