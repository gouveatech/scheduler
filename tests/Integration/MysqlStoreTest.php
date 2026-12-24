<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Integration;

use DateTimeImmutable;
use GouveaTech\Scheduler\Store\PdoSchedulerStore;
use GouveaTech\Scheduler\Tests\Support\Services;
use GouveaTech\Scheduler\Tests\Support\StoreConformance;
use PDO;
use PHPUnit\Framework\TestCase;

/** The PDO store on a real MySQL 8.4 server. */
final class MysqlStoreTest extends TestCase
{
    use StoreConformance;

    private ?PDO $pdo = null;

    protected function pdo(): PDO
    {
        return $this->pdo ??= Services::pdo('mysql');
    }

    protected function setUp(): void
    {
        foreach (['gts_', 'gts_ret_', 'gts_tamper_', 'gts_one_', 'gts_two_', 'gts_kill_', 'gts_perm_', 'gts_case_', 'gts_ledger_'] as $prefix) {
            $this->pdo()->exec('DROP TABLE IF EXISTS ' . $prefix . 'state, ' . $prefix . 'history, ' . $prefix . 'occurrences');
        }
    }

    public function testAFactoryReconnectsAfterTheServerKillsTheConnection(): void
    {
        $connections = [];
        $store = new PdoSchedulerStore(static function () use (&$connections): PDO {
            return $connections[] = Services::pdo('mysql');
        }, 'gts_kill_', initializeSchema: true);
        self::assertTrue($store->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z')));
        $statement = $connections[0]->query('SELECT CONNECTION_ID()');
        self::assertNotFalse($statement);
        $id = $statement->fetchColumn();
        self::assertIsNumeric($id);
        $this->pdo()->exec('KILL ' . (int) $id);
        usleep(200_000);

        self::assertTrue($store->advance('m', new DateTimeImmutable('2026-03-01T12:01:00Z')), 'reconnected once and retried');
        self::assertCount(2, $connections);
        self::assertSame('2026-03-01T12:01:00+00:00', $store->get('m')?->cursor?->format('c'));
    }
}
