<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Integration;

use DateTimeImmutable;
use GouveaTech\Scheduler\Store\PdoSchedulerStore;
use GouveaTech\Scheduler\Exception\StoreException;
use GouveaTech\Scheduler\Tests\Support\Services;
use GouveaTech\Scheduler\Tests\Support\StoreConformance;
use PDO;
use PHPUnit\Framework\TestCase;

/** The PDO store on a real PostgreSQL 17 server. */
final class PgsqlStoreTest extends TestCase
{
    use StoreConformance;

    private ?PDO $pdo = null;

    protected function pdo(): PDO
    {
        return $this->pdo ??= Services::pdo('pgsql');
    }

    protected function setUp(): void
    {
        foreach (['gts_', 'gts_ret_', 'gts_tamper_', 'gts_one_', 'gts_two_', 'gts_kill_', 'gts_perm_', 'gts_case_', 'gts_ledger_', 'gts_tx_'] as $prefix) {
            $this->pdo()->exec('DROP TABLE IF EXISTS ' . $prefix . 'state, ' . $prefix . 'history, ' . $prefix . 'occurrences');
        }
    }

    public function testAFactoryReconnectsAfterTheServerTerminatesTheBackend(): void
    {
        $connections = [];
        $store = new PdoSchedulerStore(static function () use (&$connections): PDO {
            return $connections[] = Services::pdo('pgsql');
        }, 'gts_kill_', initializeSchema: true);
        self::assertTrue($store->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z')));
        $statement = $connections[0]->query('SELECT pg_backend_pid()');
        self::assertNotFalse($statement);
        $pid = $statement->fetchColumn();
        self::assertIsNumeric($pid);
        $this->pdo()->query('SELECT pg_terminate_backend(' . (int) $pid . ')');
        usleep(200_000);

        self::assertTrue($store->advance('m', new DateTimeImmutable('2026-03-01T12:01:00Z')), 'reconnected once and retried');
        self::assertCount(2, $connections);
    }

    public function testConcurrentUpsertsNeverMoveTheCursorBack(): void
    {
        $a = new PdoSchedulerStore(Services::pdo('pgsql'), 'gts_', initializeSchema: true);
        $b = new PdoSchedulerStore(Services::pdo('pgsql'), 'gts_');
        $moved = 0;
        for ($minute = 0; $minute < 30; $minute++) {
            $at = new DateTimeImmutable(sprintf('2026-03-01T12:%02d:00Z', $minute));
            $moved += (int) $a->advance('m', $at) + (int) $b->advance('m', $at);
            $b->advance('m', $at->modify('-5 minutes'));
        }
        self::assertSame(30, $moved, 'exactly one of the two instances moved the cursor each time');
        self::assertSame('2026-03-01T12:29:00+00:00', $a->get('m')?->cursor?->format('c'));
    }

    public function testPermanentErrorInsideCallerTransactionIsNotProbedOrReconnected(): void
    {
        $connections = [];
        $store = new PdoSchedulerStore(static function () use (&$connections): PDO {
            return $connections[] = Services::pdo('pgsql');
        }, 'gts_tx_', initializeSchema: true);
        $connection = $connections[0];
        self::assertTrue($store->advance('m', new DateTimeImmutable('2026-03-01T12:00:00Z')));
        self::assertTrue($connection->beginTransaction());
        $connection->exec('DROP TABLE gts_tx_state');

        try {
            $store->get('m');
            self::fail('A missing table inside an aborted PostgreSQL transaction must surface as a store error.');
        } catch (StoreException) {
            self::assertTrue($connection->inTransaction());
        }

        self::assertTrue($connection->rollBack());
        self::assertCount(1, $connections, 'the failed operation must not reconnect outside the caller transaction');
        self::assertNotNull($store->get('m'), 'rollback restores the table and the same connection remains usable');
    }
}
