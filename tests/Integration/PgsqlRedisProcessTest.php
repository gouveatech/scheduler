<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Integration;

use GouveaTech\Scheduler\Tests\Support\ProcessScenarios;
use GouveaTech\Scheduler\Tests\Support\Services;
use PHPUnit\Framework\TestCase;

/**
 * Independent processes sharing PostgreSQL 17 state and Redis 7.4 locks. gouveatech/cache has no PostgreSQL lock
 * backend, so PostgreSQL deployments take their locks from Redis (or MySQL).
 */
final class PgsqlRedisProcessTest extends TestCase
{
    use ProcessScenarios;

    protected function backend(string $dir, string $prefix): array
    {
        return ['GTS_STATE' => 'pgsql', 'GTS_LOCKS' => 'redis'] + Services::environment('pgsql', 'redis');
    }
}
