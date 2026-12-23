<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Integration;

use GouveaTech\Scheduler\Tests\Support\ProcessScenarios;
use GouveaTech\Scheduler\Tests\Support\Services;
use PHPUnit\Framework\TestCase;

/** Independent processes sharing MySQL 8.4 state and MySQL locks (several hosts could share them). */
final class MysqlProcessTest extends TestCase
{
    use ProcessScenarios;

    protected function backend(string $dir, string $prefix): array
    {
        return ['GTS_STATE' => 'mysql', 'GTS_LOCKS' => 'mysql'] + Services::environment('mysql');
    }
}
