<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Support;

use PDO;
use PHPUnit\Framework\Assert;
use Redis;

/**
 * Real services for the integration suite (CI service containers). A missing service fails the test: the
 * integration suite never skips.
 */
final class Services
{
    private static function env(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || $value === '') {
            Assert::fail($name . ' is not set: the integration suite needs real MySQL, PostgreSQL and Redis services.');
        }

        return $value;
    }

    public static function pdo(string $driver): PDO
    {
        $upper = strtoupper($driver);
        $user = getenv('GTS_' . $upper . '_USER');
        $password = getenv('GTS_' . $upper . '_PASSWORD');
        $pdo = new PDO(self::env('GTS_' . $upper . '_DSN'), is_string($user) ? $user : null, is_string($password) ? $password : null);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    /** @return array<string, string> the connection settings the child processes read */
    public static function environment(string ...$drivers): array
    {
        $env = [];
        foreach ($drivers as $driver) {
            if ($driver === 'redis') {
                $env['GTS_REDIS_HOST'] = self::env('GTS_REDIS_HOST');
                $port = getenv('GTS_REDIS_PORT');
                $env['GTS_REDIS_PORT'] = is_string($port) && $port !== '' ? $port : '6379';
                continue;
            }
            $upper = strtoupper($driver);
            $env['GTS_' . $upper . '_DSN'] = self::env('GTS_' . $upper . '_DSN');
            foreach (['USER', 'PASSWORD'] as $part) {
                $value = getenv('GTS_' . $upper . '_' . $part);
                $env['GTS_' . $upper . '_' . $part] = is_string($value) ? $value : '';
            }
        }

        return $env;
    }

    public static function redis(): Redis
    {
        $redis = new Redis();
        $port = getenv('GTS_REDIS_PORT');
        $redis->connect(self::env('GTS_REDIS_HOST'), is_string($port) && $port !== '' ? (int) $port : 6379, 2.0);

        return $redis;
    }
}
