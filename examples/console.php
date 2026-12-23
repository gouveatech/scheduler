<?php

declare(strict_types=1);

/*
 * The console entry point an application ships, with synthetic tasks. State lives in a SQLite file and locks in a
 * directory next to it (one host). Use MySQL or PostgreSQL state and MySQL or Redis locks for several hosts.
 *
 *   php examples/console.php scheduler:list
 *   php examples/console.php scheduler:next --count=3
 *   php examples/console.php scheduler:run            (from cron, every minute)
 *   php examples/console.php scheduler:work --stop-file=/run/app/scheduler.stop
 *   php examples/console.php scheduler:status --history=10
 */

use GouveaTech\Cache\Lock\FileLockBackend;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Console\Application;
use GouveaTech\Console\CommandRegistry;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Execution\TaskRunner;
use GouveaTech\Scheduler\Integration\Console\SchedulerCommands;
use GouveaTech\Scheduler\Lock\CacheLockProvider;
use GouveaTech\Scheduler\Schedule;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\Store\PdoSchedulerStore;

// From a clone (vendor/ inside the package) or from an installed package (vendor/gouveatech/scheduler/examples).
foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 3) . '/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

$data = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gouveatech-scheduler-example';
if (!is_dir($data)) {
    mkdir($data, 0o700, true);
}

$schedule = new Schedule('America/Sao_Paulo');
$schedule->call('cleanup.sessions', static function (TaskContext $context): void {
    // Synthetic work: a real task would delete expired rows here.
})->everyMinutes(15)->description('Remove expired synthetic sessions');
$schedule->call('reports.weekly', static function (TaskContext $context): void {
})->weeklyOn(1, '07:00')->between('06:00', '09:00')->description('Weekly synthetic report');

$factory = static function () use ($schedule, $data): Scheduler {
    $store = new PdoSchedulerStore(static fn (): PDO => new PDO('sqlite:' . $data . DIRECTORY_SEPARATOR . 'scheduler.sqlite'), initializeSchema: true);

    return new Scheduler($schedule->registry(), $store, $store, new CacheLockProvider(new LockManager(new FileLockBackend($data . DIRECTORY_SEPARATOR . 'locks'))), new TaskRunner());
};

$registry = new CommandRegistry();
SchedulerCommands::register($registry, $factory);
$argv = $_SERVER['argv'] ?? [];
exit((new Application($registry->freeze(), '0.1.0'))->run(is_array($argv) ? array_values(array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $argv)) : []));
