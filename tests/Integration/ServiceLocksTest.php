<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Integration;

use GouveaTech\Cache\Contract\LockBackendInterface;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Cache\Lock\PdoLockBackend;
use GouveaTech\Cache\Lock\RedisLockBackend;
use GouveaTech\Scheduler\Lock\CacheLockProvider;
use GouveaTech\Scheduler\Tests\Support\Services;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Task locks on real MySQL and Redis through the public gouveatech/cache lock API. */
final class ServiceLocksTest extends TestCase
{
    /** @return iterable<string, array{\Closure(): LockBackendInterface}> */
    public static function backends(): iterable
    {
        yield 'mysql' => [static fn (): LockBackendInterface => new PdoLockBackend(Services::pdo('mysql'), 'gtsl_')];
        yield 'redis' => [static fn (): LockBackendInterface => new RedisLockBackend(Services::redis(), 'gts-locks-test:')];
    }

    /** @param \Closure(): LockBackendInterface $backend */
    #[DataProvider('backends')]
    public function testOwnershipAndExpiry(\Closure $backend): void
    {
        $one = new CacheLockProvider(new LockManager($backend()));
        $two = new CacheLockProvider(new LockManager($backend()));
        self::assertTrue($one->sharedAcrossProcesses());
        self::assertTrue($one->sharedAcrossHosts());
        $name = 'gouveatech-scheduler:lock-test-' . bin2hex(random_bytes(4));

        $first = $one->acquire($name, 1);
        self::assertNotNull($first);
        self::assertNull($two->acquire($name, 30), 'held by another owner');
        usleep(1_300_000);

        $second = $two->acquire($name, 30);
        self::assertNotNull($second, 'an expired lease can be taken over');
        self::assertFalse($first->renew(30), 'the old owner cannot renew a lease it lost');
        self::assertFalse($first->release(), 'the old owner cannot release the new owner\'s lock');
        self::assertNull($one->acquire($name, 30), 'the new owner still holds it');
        self::assertTrue($second->renew(30));
        self::assertTrue($second->release());
        self::assertNotNull($one->acquire($name, 1));
    }
}
