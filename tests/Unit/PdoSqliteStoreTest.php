<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Tests\Unit;

use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Exception\StoreException;
use GouveaTech\Scheduler\Store\PdoSchedulerStore;
use GouveaTech\Scheduler\Tests\Support\StoreConformance;
use GouveaTech\Scheduler\Tests\Support\TempDirectory;
use PDO;
use PHPUnit\Framework\TestCase;

final class PdoSqliteStoreTest extends TestCase
{
    use StoreConformance;

    private ?PDO $pdo = null;

    private string $path = '';

    protected function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->path = TempDirectory::create('gts-sqlite') . DIRECTORY_SEPARATOR . 'state.sqlite';
            $this->pdo = new PDO('sqlite:' . $this->path);
        }

        return $this->pdo;
    }

    public function testInvalidConfigurationIsRejected(): void
    {
        foreach ([
            static fn (PDO $pdo): PdoSchedulerStore => new PdoSchedulerStore($pdo, 'Bad-Prefix'),
            static fn (PDO $pdo): PdoSchedulerStore => new PdoSchedulerStore($pdo, 'x; DROP TABLE y; --'),
            static fn (PDO $pdo): PdoSchedulerStore => new PdoSchedulerStore($pdo, 'gts_', 0),
            static fn (PDO $pdo): PdoSchedulerStore => new PdoSchedulerStore($pdo, 'gts_', 100, false, 61),
        ] as $invalid) {
            try {
                $invalid($this->pdo());
                self::fail('Invalid store configuration accepted.');
            } catch (InvalidScheduleException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testErrorsNeverContainTheDsnOrTheQuery(): void
    {
        $store = new PdoSchedulerStore($this->pdo(), 'gts_missing_');
        try {
            $store->get('m');
            self::fail('A missing table must fail.');
        } catch (StoreException $error) {
            self::assertMatchesRegularExpression('/\AThe scheduler store failed \(SQLSTATE [0-9A-Z]{5}\)\.\z/', $error->getMessage());
            self::assertStringNotContainsString($this->path, $error->getMessage());
            self::assertNull($error->getPrevious(), 'the PDO exception, with its DSN and SQL, is not chained');
        }
    }

    public function testAFactoryReconnectsLazily(): void
    {
        $this->pdo();
        $connections = 0;
        $store = new PdoSchedulerStore(function () use (&$connections): PDO {
            $connections++;

            return new PDO('sqlite:' . $this->path);
        }, 'gts_lazy_', initializeSchema: true);
        $store->advance('m', new \DateTimeImmutable('2026-03-01T12:00:00Z'));
        self::assertSame(1, $connections);
        self::assertNotNull($store->get('m'));
        self::assertSame(1, $connections);

        $broken = new PdoSchedulerStore(static function (): PDO {
            throw new \PDOException('SQLSTATE[HY000] [2002] host=db.internal password=synthetic');
        });
        try {
            $broken->get('m');
            self::fail('A failing factory must fail.');
        } catch (StoreException $error) {
            self::assertStringNotContainsString('synthetic', $error->getMessage());
        }
    }

    public function testConcurrentConnectionsShareTheCursor(): void
    {
        $this->pdo();
        $a = new PdoSchedulerStore(new PDO('sqlite:' . $this->path), 'gts_shared_', initializeSchema: true);
        $b = new PdoSchedulerStore(new PDO('sqlite:' . $this->path), 'gts_shared_');
        self::assertTrue($a->advance('m', new \DateTimeImmutable('2026-03-01T12:00:00Z')));
        self::assertFalse($b->advance('m', new \DateTimeImmutable('2026-03-01T12:00:00Z')), 'the second instance sees the first one\'s write');
        self::assertSame('2026-03-01T12:00:00+00:00', $b->get('m')?->cursor?->format('c'));
    }
}
