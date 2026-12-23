<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Integration;

use GouveaTech\Scheduler\Tests\Support\ProcessScenarios;
use GouveaTech\Scheduler\Tests\Support\Services;
use PHPUnit\Framework\TestCase;

/** Independent processes sharing SQLite state and Redis 7.4 locks. */
final class SqliteRedisProcessTest extends TestCase
{
    use ProcessScenarios;

    protected function backend(string $dir, string $prefix): array
    {
        return ['GTS_STATE' => 'sqlite:' . $dir . DIRECTORY_SEPARATOR . 'state.sqlite', 'GTS_LOCKS' => 'redis'] + Services::environment('redis');
    }
}
