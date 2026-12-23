<?php

declare(strict_types=1);

namespace GouveaTech\Scheduler\Store;

use Closure;
use DateTimeImmutable;
use GouveaTech\Scheduler\Contract\ExecutionHistoryInterface;
use GouveaTech\Scheduler\Contract\OccurrenceLedgerInterface;
use GouveaTech\Scheduler\Contract\TaskStateStoreInterface;
use GouveaTech\Scheduler\Exception\InvalidScheduleException;
use GouveaTech\Scheduler\Exception\StoreException;
use GouveaTech\Scheduler\Execution\ExecutionRecord;
use GouveaTech\Scheduler\Execution\TaskState;
use GouveaTech\Scheduler\Execution\TaskStatus;
use GouveaTech\Scheduler\Internal\Micro;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Scheduler state and bounded history in SQLite, MySQL/MariaDB or PostgreSQL, shared by every process (and host,
 * for a server database) that uses the same database and prefix.
 *
 * - The cursor moves with one atomic upsert whose condition only lets it grow: concurrent instances can never move
 *   it back, and advance() tells which instance actually moved it.
 * - Records are plain JSON rebuilt field by field (ExecutionRecord::fromJson): nothing is unserialized. A record
 *   that fails validation is ignored by reads, so a tampered row can neither inject objects nor block scheduling.
 * - History keeps at most $retention records per unit; older ones are deleted on write.
 * - Idempotent operations retry transient errors (busy database, deadlock, lock wait, serialization failure). A
 *   factory closure reconnects after a lost connection; caller transactions and history writes are not replayed.
 *   Errors never include the DSN.
 */
final class PdoSchedulerStore implements TaskStateStoreInterface, ExecutionHistoryInterface, OccurrenceLedgerInterface
{
    private ?PDO $pdo = null;

    /** @var (Closure(): PDO)|null */
    private readonly ?Closure $factory;

    private readonly string $state;

    private readonly string $history;

    private readonly string $occurrence;

    private ?string $driver = null;

    /** @param PDO|(Closure(): PDO) $connection */
    public function __construct(
        PDO|Closure $connection,
        string $prefix = 'gts_',
        private readonly int $retention = 100,
        bool $initializeSchema = false,
        private readonly int $sqliteBusyTimeoutSeconds = 5,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,30}\z/D', $prefix) !== 1) {
            throw new InvalidScheduleException('A store prefix is a lowercase identifier of at most 31 characters.');
        }
        if ($retention < 1 || $retention > 10_000) {
            throw new InvalidScheduleException('History retention is 1 to 10000 records per unit.');
        }
        if ($sqliteBusyTimeoutSeconds < 0 || $sqliteBusyTimeoutSeconds > 60) {
            throw new InvalidScheduleException('The SQLite busy timeout is 0 to 60 seconds.');
        }
        $this->state = $prefix . 'state';
        $this->history = $prefix . 'history';
        $this->occurrence = $prefix . 'occurrences';
        if ($connection instanceof PDO) {
            $this->factory = null;
            $this->pdo = $this->prepareConnection($connection);
        } else {
            $this->factory = $connection;
        }
        if ($initializeSchema) {
            $this->createSchema();
        }
    }

    /** Create the state, history and occurrence-ledger tables and the history index if they do not exist. */
    public function createSchema(): void
    {
        $this->attempt(function (PDO $pdo): void {
            $driver = $this->driver($pdo);
            if ($driver === 'mysql') {
                $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->state . ' (unit_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY, '
                    . 'cursor_us BIGINT NULL, paused SMALLINT NOT NULL DEFAULT 0, last_run TEXT NULL, updated_us BIGINT NOT NULL) ENGINE=InnoDB');
                $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->history . ' (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, '
                    . 'unit_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, status VARCHAR(32) NOT NULL, occurrence_us BIGINT NOT NULL, '
                    . 'record TEXT NOT NULL, INDEX ' . $this->history . '_unit (unit_key, id)) ENGINE=InnoDB');
                $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->occurrence . ' (unit_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, '
                    . 'occurrence_us BIGINT NOT NULL, status VARCHAR(32) NOT NULL, PRIMARY KEY (unit_key, occurrence_us)) ENGINE=InnoDB');

                return;
            }
            $id = $driver === 'pgsql' ? 'id BIGSERIAL PRIMARY KEY' : 'id INTEGER PRIMARY KEY AUTOINCREMENT';
            $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->state . ' (unit_key VARCHAR(255) NOT NULL PRIMARY KEY, cursor_us BIGINT NULL, '
                . 'paused SMALLINT NOT NULL DEFAULT 0, last_run TEXT NULL, updated_us BIGINT NOT NULL)');
            $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->history . ' (' . $id . ', unit_key VARCHAR(255) NOT NULL, status VARCHAR(32) NOT NULL, '
                . 'occurrence_us BIGINT NOT NULL, record TEXT NOT NULL)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS ' . $this->history . '_unit ON ' . $this->history . ' (unit_key, id)');
            $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $this->occurrence . ' (unit_key VARCHAR(255) NOT NULL, occurrence_us BIGINT NOT NULL, '
                . 'status VARCHAR(32) NOT NULL, PRIMARY KEY (unit_key, occurrence_us))');
        });
    }

    public function get(string $unitKey): ?TaskState
    {
        return $this->attempt(function (PDO $pdo) use ($unitKey): ?TaskState {
            $statement = $this->run($pdo, 'SELECT unit_key, cursor_us, paused, last_run FROM ' . $this->state . ' WHERE unit_key = ?', [$unitKey]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $this->toState($row) : null;
        });
    }

    public function advance(string $unitKey, DateTimeImmutable $cursor): bool
    {
        $micro = Micro::of($cursor);

        return $this->attempt(function (PDO $pdo) use ($unitKey, $micro): bool {
            $now = Micro::of(new DateTimeImmutable());
            if ($this->driver($pdo) === 'mysql') {
                // Assignments run left to right: updated_us is computed while cursor_us still holds the old value.
                $sql = 'INSERT INTO ' . $this->state . ' (unit_key, cursor_us, paused, last_run, updated_us) VALUES (?, ?, 0, NULL, ?) '
                    . 'ON DUPLICATE KEY UPDATE '
                    . 'updated_us = IF(cursor_us IS NULL OR cursor_us < VALUES(cursor_us), VALUES(updated_us), updated_us), '
                    . 'cursor_us = IF(cursor_us IS NULL OR cursor_us < VALUES(cursor_us), VALUES(cursor_us), cursor_us)';
            } else {
                $sql = 'INSERT INTO ' . $this->state . ' (unit_key, cursor_us, paused, last_run, updated_us) VALUES (?, ?, 0, NULL, ?) '
                    . 'ON CONFLICT (unit_key) DO UPDATE SET cursor_us = excluded.cursor_us, updated_us = excluded.updated_us '
                    . 'WHERE ' . $this->state . '.cursor_us IS NULL OR ' . $this->state . '.cursor_us < excluded.cursor_us';
            }

            return $this->run($pdo, $sql, [$unitKey, $micro, $now])->rowCount() > 0;
        });
    }

    public function saveLastRun(string $unitKey, ExecutionRecord $record): void
    {
        $this->upsertColumn($unitKey, 'last_run', $record->toJson());
    }

    public function setPaused(string $unitKey, bool $paused): void
    {
        $this->upsertColumn($unitKey, 'paused', $paused ? 1 : 0);
    }

    public function all(): array
    {
        return $this->attempt(function (PDO $pdo): array {
            $states = [];
            foreach ($this->run($pdo, 'SELECT unit_key, cursor_us, paused, last_run FROM ' . $this->state . ' ORDER BY unit_key', [])->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $state = $this->toState($row);
                    $states[$state->unitKey] = $state;
                }
            }

            return $states;
        });
    }

    public function record(ExecutionRecord $record): void
    {
        // History is not safe to replay after an uncertain insert: a second insert would duplicate the same event.
        $this->attempt(function (PDO $pdo) use ($record): void {
            $this->run($pdo, 'INSERT INTO ' . $this->history . ' (unit_key, status, occurrence_us, record) VALUES (?, ?, ?, ?)', [
                $record->unitKey,
                $record->status->value,
                Micro::of($record->occurrence),
                $record->toJson(),
            ]);
            $boundary = $this->run($pdo, 'SELECT id FROM ' . $this->history . ' WHERE unit_key = ? ORDER BY id DESC LIMIT 1 OFFSET ' . $this->retention, [$record->unitKey])->fetchColumn();
            if ($boundary !== false && $boundary !== null) {
                $this->run($pdo, 'DELETE FROM ' . $this->history . ' WHERE unit_key = ? AND id <= ?', [$record->unitKey, $this->integer($boundary)]);
            }
        }, retrySafe: false);
    }

    public function isHandled(string $unitKey, DateTimeImmutable $occurrence): bool
    {
        return $this->attempt(function (PDO $pdo) use ($unitKey, $occurrence): bool {
            return $this->run($pdo, 'SELECT 1 FROM ' . $this->occurrence . ' WHERE unit_key = ? AND occurrence_us = ?',
                [$unitKey, Micro::of($occurrence)])->fetchColumn() !== false;
        });
    }

    public function markHandled(string $unitKey, DateTimeImmutable $occurrence, TaskStatus $status): bool
    {
        $micro = Micro::of($occurrence);

        return $this->attempt(function (PDO $pdo) use ($unitKey, $micro, $status): bool {
            $sql = $this->driver($pdo) === 'mysql'
                ? 'INSERT IGNORE INTO ' . $this->occurrence . ' (unit_key, occurrence_us, status) VALUES (?, ?, ?)'
                : 'INSERT INTO ' . $this->occurrence . ' (unit_key, occurrence_us, status) VALUES (?, ?, ?) ON CONFLICT (unit_key, occurrence_us) DO NOTHING';

            return $this->run($pdo, $sql, [$unitKey, $micro, $status->value])->rowCount() > 0;
        });
    }

    public function pruneHandledThrough(string $unitKey, DateTimeImmutable $occurrence): void
    {
        $this->attempt(function (PDO $pdo) use ($unitKey, $occurrence): void {
            $this->run($pdo, 'DELETE FROM ' . $this->occurrence . ' WHERE unit_key = ? AND occurrence_us <= ?',
                [$unitKey, Micro::of($occurrence)]);
        });
    }

    public function recent(?string $unitKey = null, int $limit = 20): array
    {
        $limit = max(1, min(1_000, $limit));

        return $this->attempt(function (PDO $pdo) use ($unitKey, $limit): array {
            $statement = $unitKey === null
                ? $this->run($pdo, 'SELECT record FROM ' . $this->history . ' ORDER BY id DESC LIMIT ' . $limit, [])
                : $this->run($pdo, 'SELECT record FROM ' . $this->history . ' WHERE unit_key = ? ORDER BY id DESC LIMIT ' . $limit, [$unitKey]);
            $records = [];
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $json) {
                $record = is_string($json) ? $this->decode($json) : null;
                if ($record !== null) {
                    $records[] = $record;
                }
            }

            return $records;
        });
    }

    public function sharedAcrossProcesses(): bool
    {
        return true;
    }

    private function upsertColumn(string $unitKey, string $column, int|string $value): void
    {
        $this->attempt(function (PDO $pdo) use ($unitKey, $column, $value): void {
            $paused = $column === 'paused' ? $value : 0;
            $last = $column === 'last_run' ? $value : null;
            $now = Micro::of(new DateTimeImmutable());
            $sql = 'INSERT INTO ' . $this->state . ' (unit_key, cursor_us, paused, last_run, updated_us) VALUES (?, NULL, ?, ?, ?) '
                . ($this->driver($pdo) === 'mysql'
                    ? 'ON DUPLICATE KEY UPDATE ' . $column . ' = VALUES(' . $column . '), updated_us = VALUES(updated_us)'
                    : 'ON CONFLICT (unit_key) DO UPDATE SET ' . $column . ' = excluded.' . $column . ', updated_us = excluded.updated_us');
            $this->run($pdo, $sql, [$unitKey, $paused, $last, $now]);
        });
    }

    /** @param array<array-key, mixed> $row */
    private function toState(array $row): TaskState
    {
        $key = $row['unit_key'] ?? null;
        if (!is_string($key)) {
            throw new StoreException('A stored scheduler state row is invalid.');
        }
        $cursor = $row['cursor_us'] ?? null;
        $last = $row['last_run'] ?? null;

        return new TaskState(
            $key,
            $cursor === null ? null : Micro::toDate($this->integer($cursor)),
            $this->integer($row['paused'] ?? 0) === 1,
            is_string($last) ? $this->decode($last) : null,
        );
    }

    private function decode(string $json): ?ExecutionRecord
    {
        try {
            return ExecutionRecord::fromJson($json);
        } catch (StoreException) {
            return null;
        }
    }

    private function integer(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?[0-9]{1,19}\z/D', $value) === 1) {
            return (int) $value;
        }

        throw new StoreException('A stored scheduler value is not an integer.');
    }

    /** @param list<int|string|null> $parameters */
    private function run(PDO $pdo, string $sql, array $parameters): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        foreach ($parameters as $index => $value) {
            $statement->bindValue($index + 1, $value, match (true) {
                is_int($value) => PDO::PARAM_INT,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
        $statement->execute();

        return $statement;
    }

    /**
     * @template T
     *
     * @param Closure(PDO): T $operation
     *
     * @return T
     */
    private function attempt(Closure $operation, bool $retrySafe = true): mixed
    {
        $reconnected = false;
        for ($try = 1; ; $try++) {
            $pdo = null;
            $callerTransaction = null;
            try {
                $pdo = $this->connection();
                $callerTransaction = $pdo->inTransaction();
                return $operation($pdo);
            } catch (PDOException $error) {
                if ($pdo === null) {
                    throw new StoreException('The scheduler store failed (SQLSTATE ' . $this->sqlState($error) . ').');
                }
                // inTransaction() runs before the closure, so an exception here cannot mean the closure's write
                // applied. A dead connection can still be replaced safely for retry-safe operations.
                if ($callerTransaction === null) {
                    if ($retrySafe && $this->factory !== null && !$reconnected && ($this->isDisconnect($error) || !$this->isAlive())) {
                        $reconnected = true;
                        $this->pdo = null;
                        continue;
                    }

                    throw new StoreException('The scheduler store failed (SQLSTATE ' . $this->sqlState($error) . ').');
                }
                // Never probe, reconnect or replay inside a transaction owned by the caller. In PostgreSQL a failed
                // statement aborts that transaction; a SELECT 1 probe would hide the original error and escape it.
                if ($callerTransaction || !$retrySafe) {
                    throw new StoreException('The scheduler store failed (SQLSTATE ' . $this->sqlState($error) . ').');
                }
                if ($this->isTransient($error) && $try < 4) {
                    usleep(25_000 * $try);
                    continue;
                }
                if ($this->factory !== null && !$reconnected && ($this->isDisconnect($error) || !$this->isAlive())) {
                    $reconnected = true;
                    $this->pdo = null;
                    continue;
                }

                throw new StoreException('The scheduler store failed (SQLSTATE ' . $this->sqlState($error) . ').');
            }
        }
    }

    private function connection(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        if ($this->factory === null) {
            throw new StoreException('The scheduler store has no connection.');
        }
        try {
            $pdo = ($this->factory)();
        } catch (PDOException) {
            throw new StoreException('The scheduler store could not connect.');
        }

        return $this->pdo = $this->prepareConnection($pdo);
    }

    private function prepareConnection(PDO $pdo): PDO
    {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $driver = $this->driver($pdo);
        if ($driver === 'sqlite') {
            $pdo->setAttribute(PDO::ATTR_TIMEOUT, $this->sqliteBusyTimeoutSeconds);
        }

        return $pdo;
    }

    private function driver(PDO $pdo): string
    {
        if ($this->driver !== null) {
            return $this->driver;
        }
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver, ['sqlite', 'mysql', 'pgsql'], true)) {
            throw new StoreException('The scheduler store supports SQLite, MySQL/MariaDB and PostgreSQL only.');
        }

        return $this->driver = $driver;
    }

    private function isTransient(PDOException $error): bool
    {
        $state = $this->sqlState($error);
        $code = $this->driverCode($error);

        return in_array($state, ['40001', '40P01', '55P03'], true)
            || ($this->driver === 'mysql' && in_array($code, [1205, 1213], true))
            || ($this->driver === 'sqlite' && in_array($code, [5, 6], true));
    }

    private function isDisconnect(PDOException $error): bool
    {
        $state = $this->sqlState($error);
        $code = $this->driverCode($error);

        return str_starts_with($state, '08') || in_array($state, ['57P01', '57P02', '57P03'], true)
            || in_array($code, [2002, 2006, 2013], true)
            || str_contains($error->getMessage(), 'server has gone away') || str_contains($error->getMessage(), 'no connection to the server');
    }

    /**
     * Whether the current connection still answers. pdo_pgsql reports a connection closed by the server (for
     * example pg_terminate_backend) as a generic SQLSTATE HY000, so the error alone cannot tell a lost connection
     * from a statement error: a trivial query on the same connection can.
     */
    private function isAlive(): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        try {
            $this->pdo->query('SELECT 1');

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    private function driverCode(PDOException $error): int
    {
        $code = is_array($error->errorInfo) ? ($error->errorInfo[1] ?? null) : null;

        return is_int($code) ? $code : (is_string($code) && preg_match('/\A[0-9]{1,9}\z/D', $code) === 1 ? (int) $code : 0);
    }

    private function sqlState(PDOException $error): string
    {
        $state = is_array($error->errorInfo) ? ($error->errorInfo[0] ?? null) : null;
        $state = is_string($state) ? $state : (string) $error->getCode();

        return preg_match('/\A[0-9A-Z]{5}\z/D', $state) === 1 ? $state : 'HY000';
    }
}
