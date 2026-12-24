<?php

declare(strict_types=1);

/*
 * A real scheduler console application for process tests. Configuration comes from the environment only, with
 * synthetic tasks; nothing from the environment is ever executed or passed to a shell.
 *
 *   GTS_STATE         sqlite:<path> | mysql | pgsql       state and history store
 *   GTS_LOCKS         file:<dir> | sqlite:<path> | mysql | redis
 *   GTS_PREFIX        table and lock prefix (lowercase letters, digits, underscores)
 *   GTS_NOW           fixed ISO 8601 instant for the scheduler clock (lock leases always use real time)
 *   GTS_LOG           JSON-lines log of task starts and ends
 *   GTS_SLEEP_MS      how long each task runs
 *   GTS_LOCK_SECONDS  task lock lease
 *   GTS_RENEW_MS      renew the lock every N ms while running (0: never)
 *   GTS_START_AT_MS   wait until this Unix time in ms before starting, so processes overlap
 *   GTS_TENANTS       tenant count for the per-tenant task
 *   GTS_EVERY         interval in seconds for the "tick" task (0: the task is not declared)
 *   GTS_LOOKBACK      first-sight lookback seconds, for bounded adversarial tests
 *   GTS_ALLOW_OVERLAP use occurrence locks for the "tick" task when set to 1
 *   GTS_LEDGER_LIMIT  occurrence ledger limit for overlapping tasks (default 1000)
 *   GTS_MYSQL_DSN / GTS_MYSQL_USER / GTS_MYSQL_PASSWORD, GTS_PGSQL_DSN / ..., GTS_REDIS_HOST / GTS_REDIS_PORT
 */

use GouveaTech\Cache\Lock\FileLockBackend;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Cache\Lock\PdoLockBackend;
use GouveaTech\Cache\Lock\RedisLockBackend;
use GouveaTech\Console\Application;
use GouveaTech\Console\CommandRegistry;
use GouveaTech\Scheduler\Clock\ManualClock;
use GouveaTech\Scheduler\Clock\SystemClock;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Execution\TaskRunner;
use GouveaTech\Scheduler\Integration\Console\SchedulerCommands;
use GouveaTech\Scheduler\Lock\CacheLockProvider;
use GouveaTech\Scheduler\Schedule;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerOptions;
use GouveaTech\Scheduler\Store\PdoSchedulerStore;
use GouveaTech\Scheduler\Task\MissedRunPolicy;
use GouveaTech\Scheduler\Task\TaskTenant;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$env = static function (string $name, string $default = ''): string {
    $value = getenv($name);

    return is_string($value) && $value !== '' ? $value : $default;
};
$int = static function (string $name, int $default) use ($env): int {
    $value = $env($name, (string) $default);

    return preg_match('/\A-?\d{1,15}\z/D', $value) === 1 ? (int) $value : $default;
};

$startAt = $int('GTS_START_AT_MS', 0);
while ($startAt > 0 && (int) (microtime(true) * 1000) < $startAt) {
    usleep(2_000);
}

$prefix = $env('GTS_PREFIX', 'gts_');
if (preg_match('/\A[a-z][a-z0-9_]{0,30}\z/D', $prefix) !== 1) {
    fwrite(STDERR, "invalid GTS_PREFIX\n");
    exit(64);
}

$connect = static function (string $driver) use ($env): PDO {
    $upper = strtoupper($driver);
    $pdo = new PDO($env('GTS_' . $upper . '_DSN'), $env('GTS_' . $upper . '_USER') ?: null, $env('GTS_' . $upper . '_PASSWORD') ?: null);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
};
$sqlite = static function (string $path): PDO {
    $pdo = new PDO('sqlite:' . $path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_TIMEOUT, 10);
    $pdo->exec('PRAGMA journal_mode=WAL');

    return $pdo;
};

$state = $env('GTS_STATE');
$storeConnection = match (true) {
    str_starts_with($state, 'sqlite:') => static fn (): PDO => $sqlite(substr($state, 7)),
    $state === 'mysql', $state === 'pgsql' => static fn (): PDO => $connect($state),
    default => null,
};
if ($storeConnection === null) {
    fwrite(STDERR, "invalid GTS_STATE\n");
    exit(64);
}

$locksSpec = $env('GTS_LOCKS');
$backend = match (true) {
    str_starts_with($locksSpec, 'file:') => new FileLockBackend(substr($locksSpec, 5)),
    str_starts_with($locksSpec, 'sqlite:') => new PdoLockBackend($sqlite(substr($locksSpec, 7)), $prefix . 'lk_'),
    $locksSpec === 'mysql' => new PdoLockBackend($connect('mysql'), $prefix . 'lk_'),
    $locksSpec === 'redis' => (static function () use ($env, $prefix): RedisLockBackend {
        $redis = new Redis();
        $redis->connect($env('GTS_REDIS_HOST', '127.0.0.1'), (int) $env('GTS_REDIS_PORT', '6379'), 2.0);

        return new RedisLockBackend($redis, 'gts-test:' . $prefix . ':');
    })(),
    default => null,
};
if ($backend === null) {
    fwrite(STDERR, "invalid GTS_LOCKS\n");
    exit(64);
}

$log = $env('GTS_LOG');
$sleepMs = max(0, $int('GTS_SLEEP_MS', 0));
$renewMs = max(0, $int('GTS_RENEW_MS', 0));
$write = static function (array $entry) use ($log): void {
    if ($log !== '') {
        file_put_contents($log, json_encode($entry + ['pid' => getmypid()], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    }
};
$task = static function (TaskContext $context) use ($write, $sleepMs, $renewMs): void {
    $write(['event' => 'start', 'unit' => $context->unitKey, 'occurrence' => $context->occurrence->getTimestamp(), 'key' => $context->occurrenceKey()]);
    $deadline = hrtime(true) + $sleepMs * 1_000_000;
    $nextRenew = hrtime(true) + $renewMs * 1_000_000;
    while (hrtime(true) < $deadline) {
        usleep(10_000);
        if ($renewMs > 0 && hrtime(true) >= $nextRenew) {
            $nextRenew = hrtime(true) + $renewMs * 1_000_000;
            if (!$context->renewLock()) {
                $write(['event' => 'renew_failed', 'unit' => $context->unitKey]);
            }
        }
        if ($context->stopRequested()) {
            break;
        }
    }
    $write(['event' => 'end', 'unit' => $context->unitKey, 'occurrence' => $context->occurrence->getTimestamp(), 'lock_lost' => $context->isLockLost()]);
};

$lockSeconds = max(1, $int('GTS_LOCK_SECONDS', 30));
$schedule = new Schedule('America/Sao_Paulo');
$schedule->call('minute', $task)->everyMinute()->withoutOverlapping($lockSeconds)->missedRuns(MissedRunPolicy::skip(600));
$tenants = max(0, min(50, $int('GTS_TENANTS', 0)));
if ($tenants > 0) {
    $schedule->call('per-tenant', $task)->everyMinute()->withoutOverlapping($lockSeconds)->missedRuns(MissedRunPolicy::skip(600))
        ->forTenants(...array_map(static fn (int $id): TaskTenant => TaskTenant::integer($id), range(1, $tenants)));
}
$every = max(0, $int('GTS_EVERY', 0));
if ($every > 0) {
    $tick = $schedule->call('tick', $task)->every($every);
    if ($env('GTS_ALLOW_OVERLAP') === '1') {
        $tick->allowOverlapping($lockSeconds);
    } else {
        $tick->withoutOverlapping($lockSeconds);
    }
    $tick->missedRuns(MissedRunPolicy::catchUp(5, 60));
}

$now = $env('GTS_NOW');
$clock = $now === '' ? new SystemClock() : new ManualClock($now);

$lookback = max(0, min(86_400, $int('GTS_LOOKBACK', 60)));
$ledgerLimit = max(1, min(100_000, $int('GTS_LEDGER_LIMIT', 1_000)));
$factory = static function () use ($schedule, $storeConnection, $prefix, $backend, $clock, $lookback, $ledgerLimit): Scheduler {
    $store = new PdoSchedulerStore($storeConnection, $prefix, 100, true);

    return new Scheduler($schedule->registry(), $store, $store, new CacheLockProvider(new LockManager($backend)), new TaskRunner(), $clock,
        new SchedulerOptions(null, firstRunLookbackSeconds: $lookback, occurrenceLedgerLimit: $ledgerLimit, lockPrefix: 'gts-' . str_replace('_', '-', rtrim($prefix, '_'))));
};

$registry = new CommandRegistry();
SchedulerCommands::register($registry, $factory);
$argv = $_SERVER['argv'] ?? [];
exit((new Application($registry->freeze(), '0.1.0'))->run(is_array($argv) ? array_values(array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $argv)) : []));
