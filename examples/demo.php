<?php

declare(strict_types=1);

/*
 * A self-contained tour with synthetic data: a schedule in New York time, SQLite state, file locks and a manual
 * clock walked across the November 2026 daylight-saving change and a simulated outage.
 *
 *   php examples/demo.php
 */

use GouveaTech\Cache\Lock\FileLockBackend;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Scheduler\Clock\ManualClock;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Execution\TaskRunner;
use GouveaTech\Scheduler\Handler\TaskHandlerRegistry;
use GouveaTech\Scheduler\Contract\TaskHandlerInterface;
use GouveaTech\Scheduler\Lock\CacheLockProvider;
use GouveaTech\Scheduler\Schedule;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\SchedulerOptions;
use GouveaTech\Scheduler\Store\PdoSchedulerStore;
use GouveaTech\Scheduler\Task\MissedRunPolicy;
use GouveaTech\Scheduler\Task\TaskTenant;
use GouveaTech\Scheduler\Time\AmbiguousTimePolicy;

// From a clone (vendor/ inside the package) or from an installed package (vendor/gouveatech/scheduler/examples).
foreach ([dirname(__DIR__) . '/vendor/autoload.php', dirname(__DIR__, 3) . '/autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gouveatech-scheduler-demo-' . bin2hex(random_bytes(4));
mkdir($work, 0o700, true);

$handlers = (new TaskHandlerRegistry())->register('reports.daily', new class () implements TaskHandlerInterface {
    public function handle(TaskContext $context, array $payload): void
    {
        printf("    report %s for tenant %s (occurrence key %s)\n", is_string($payload['report'] ?? null) ? $payload['report'] : '?', $context->tenant?->key() ?? '-', substr($context->occurrenceKey(), 0, 16));
    }
});

$schedule = new Schedule('America/New_York');
$schedule->call('heartbeat', static function (TaskContext $context): void {
    printf("    heartbeat at %s\n", $context->occurrence->format('Y-m-d H:i T'));
})->everyMinutes(30)->onAmbiguousTime(AmbiguousTimePolicy::BOTH)->description('Every 30 minutes, through the repeated hour');
$schedule->handler('daily-report', 'reports.daily', ['report' => 'synthetic-sales'])->dailyAt('01:30')
    ->forTenants(TaskTenant::integer(1), TaskTenant::text('acme'))->missedRuns(MissedRunPolicy::latest());

$store = new PdoSchedulerStore(new PDO('sqlite:' . $work . DIRECTORY_SEPARATOR . 'scheduler.sqlite'), initializeSchema: true);
$clock = new ManualClock('2026-11-01T04:45:00Z'); // 00:45 EDT, before the clocks go back
$scheduler = new Scheduler(
    $schedule->registry(),
    $store,
    $store,
    new CacheLockProvider(new LockManager(new FileLockBackend($work . DIRECTORY_SEPARATOR . 'locks'))),
    new TaskRunner($handlers),
    $clock,
    new SchedulerOptions('demo'),
);

echo "Next heartbeats (BOTH: 01:00 and 01:30 run in EDT and again in EST):\n";
foreach ($scheduler->nextRuns('heartbeat', 6) as $run) {
    echo '  ', $run->format('Y-m-d H:i T P'), "\n";
}

echo "\nTicks every 15 minutes across the change:\n";
for ($tick = 0; $tick < 12; $tick++) {
    $clock->advance(900);
    $report = $scheduler->runDue();
    if ($report->records !== []) {
        printf("  tick at %s UTC: %d record(s)\n", $clock->now()->format('H:i'), count($report->records));
    }
}

echo "\nA three-day outage, then one tick (latest: only the most recent 01:30 runs, older ones are recorded as skipped):\n";
$clock->advance(3 * 86_400);
foreach ($scheduler->runDue()->records as $record) {
    printf("  %-10s %-24s %s%s\n", $record->status->value, $record->unitKey, $record->occurrence->format('Y-m-d H:i T'), $record->skippedCount > 0 ? ' (' . $record->skippedCount . ' skipped)' : '');
}

echo "\nStatus:\n";
foreach ($scheduler->status() as $status) {
    printf("  %-24s last %-10s next %s\n", $status->unit->key, $status->lastRun?->status->value ?? '-', $status->nextRun?->format('Y-m-d H:i T') ?? '-');
}

unset($store, $scheduler);
$remove = static function (string $path) use (&$remove): void {
    foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $item) {
        if ($item !== '.' && $item !== '..') {
            $child = $path . DIRECTORY_SEPARATOR . $item;
            is_dir($child) ? $remove($child) : unlink($child);
        }
    }
    rmdir($path);
};
$remove($work);
