# GouveaTech Scheduler

Cron and interval task scheduler for the GouveaTech PHP Framework: five-field cron, calendar helpers, run-once and absolute intervals, time windows, IANA time zones with explicit daylight-saving rules, overlap locks through `gouveatech/cache`, bounded missed-run policies, a persistent state and history store, tenant and Core scope isolation, optional dispatch to `gouveatech/queues`, and console commands.

PHP 8.1–8.5. Version 0.2.0 is the source-available release ([release notes](docs/RELEASE-NOTES-v0.2.0.md)).
The published `v0.1.0` release remains under its original MIT terms.

```text
composer require gouveatech/scheduler
```

Runtime dependencies: `gouveatech/core ^0.1.0 || ^0.2.1`, `gouveatech/console ^0.1.1 || ^0.2.0`, `gouveatech/cache ^0.1.0 || ^0.2.0` and `psr/container`. Queues, Multitenant, Logging (PSR-3) and Events (PSR-14) integrations are optional.

## Quick start

```php
use GouveaTech\Cache\Lock\FileLockBackend;
use GouveaTech\Cache\Lock\LockManager;
use GouveaTech\Scheduler\Execution\TaskContext;
use GouveaTech\Scheduler\Lock\CacheLockProvider;
use GouveaTech\Scheduler\Schedule;
use GouveaTech\Scheduler\Scheduler;
use GouveaTech\Scheduler\Store\PdoSchedulerStore;
use GouveaTech\Scheduler\Task\MissedRunPolicy;

$schedule = new Schedule('America/Sao_Paulo');                 // default zone of every task
$schedule->call('cleanup.sessions', static function (TaskContext $context): void {
    // delete expired rows; must be safe to run twice
})->everyMinutes(15);
$schedule->call('reports.daily', static fn () => null)
    ->cron('30 6 * * 1-5')->missedRuns(MissedRunPolicy::latest());

$store = new PdoSchedulerStore(static fn (): PDO => new PDO('sqlite:/var/lib/app/scheduler.sqlite'), initializeSchema: true);
$locks = new CacheLockProvider(new LockManager(new FileLockBackend('/var/lib/app/scheduler-locks')));
$scheduler = new Scheduler($schedule->registry(), $store, $store, $locks);

$report = $scheduler->runDue();        // what cron calls every minute
```

`examples/demo.php` is a self-contained tour (daylight saving, an outage, status). `examples/console.php` is a console entry point.

## Defining tasks

A task has an ID (lowercase, `[a-z0-9][a-z0-9._:-]{0,99}`), an action and a trigger.

| Action | Builder |
|---|---|
| Closure from the application code | `$schedule->call('id', fn (TaskContext $c) => ...)` |
| Registered handler with a JSON-safe payload | `$schedule->handler('id', 'handler.name', ['k' => 'v'])` and a `TaskHandlerRegistry` in the `TaskRunner` |
| Dispatch to `gouveatech/queues` | `$schedule->dispatch('id', 'queue.handler', $payload, 'queue', $priority)` and a `QueueTaskDispatcher` |

| Trigger | Builder |
|---|---|
| Cron | `cron('*/5 9-17 * * MON-FRI')`, macros `@hourly`, `@daily`, `@weekly`, `@monthly`, `@yearly` |
| Calendar helpers (cron underneath) | `everyMinute()`, `everyMinutes(n)`, `hourly()`, `hourlyAt(m)`, `everyHours(h, m)`, `daily()`, `dailyAt('HH:MM')`, `weekdays('HH:MM')`, `weekends()`, `weekly()`, `weeklyOn(day, 'HH:MM')`, `monthly()`, `monthlyOn(day, 'HH:MM')` |
| Absolute interval (ignores daylight saving) | `every(seconds, ?anchor)` |
| Run once | `once(DateTimeImmutable)` |

Modifiers: `between('22:00', '06:00')` (local time window, may cross midnight), `startsAt()`, `endsAt()`, `timezone()`, `onAmbiguousTime()`, `onNonexistentTime()`, `withoutOverlapping(lockSeconds)` (default, 300 s), `allowOverlapping(lockSeconds)`, `missedRuns()`, `forTenants(TaskTenant::integer(1), ...)`, `enabled()`, `disabled()`, `description()`.

Everything is validated when the registry is built: unknown zones, impossible cron dates (`0 0 31 2 *`), out-of-range values, duplicate IDs and dialect extensions (`L`, `W`, `#`, `?`, seconds, years, `@reboot`) are rejected before anything runs.

## Semantics in one page

- **Day of month and day of week.** A field is unrestricted only when it is exactly `*`. When both are restricted, a day matches if either matches (POSIX/Vixie). `*/2` counts as restricted. `0 0 29 2 *` runs in leap years only.
- **Time zones.** Cron and calendar triggers use the local wall clock of their zone. A local time that happens twice runs once at the first instant (`AmbiguousTimePolicy::FIRST`, default), or `LAST`, or `BOTH`. A local time that does not exist runs at the transition instant (`NonexistentTimePolicy::RUN_AT_TRANSITION`, default) or is skipped (`SKIP`). `every()` counts absolute seconds and is not affected by daylight saving.
- **Missed runs.** `skip(120)` (default) runs occurrences up to 120 s late and records older ones as skipped in bounded, lock-protected chunks; `latest()` runs only the most recent one after older skips are handled; `catchUp(maxRuns, maxAge)` runs pending ones oldest first, bounded per tick and by age. No policy can produce a storm after a long outage.
- **Clock going back.** Nothing runs again: the per-task cursor never moves backwards; a `scheduler.clock.behind` event is emitted once.
- **Delivery is at least once per occurrence, never exactly once.** The cursor advances under a confirmed lease after the run. Overlapping tasks use the built-in occurrence ledger to keep out-of-order completions from skipping an earlier occurrence. A run interrupted by a crash or a lost lease may be repeated. Tasks must be safe to repeat. Queue dispatches carry an idempotency key derived from the occurrence.
- **Overlap.** By default a task holds one lock per task (and tenant) during the run: a run never overlaps another run of the same task while the lock is held. Locks expire: a run longer than its lock time must call `$context->renewLock()`; otherwise the lease is reported as lost and the result records it.
- **Overlapping occurrences.** `allowOverlapping()` uses one lock per occurrence and requires `PdoSchedulerStore` or `InMemoryStateStore` (both implement the occurrence ledger). A custom state store must implement `OccurrenceLedgerInterface` to use this mode. The ledger is bounded: a unit only runs or marks occurrences among the first `SchedulerOptions::$occurrenceLedgerLimit` (default 1000) after its cursor. If an earlier occurrence stays unresolved, later ones wait instead of piling up markers; the tick reports the unit in `TickReport::$ledgerHeld`, `scheduler:run` prints `Held back: <unit>` and a `scheduler.ledger.backpressure` event is emitted when the unit becomes held (once per held episode, not per tick). Held occurrences are not discarded: they run, or are recorded as skipped under the missed-run policy, once the gap closes.

`$scheduler->guarantees()` says whether the configured state, history and locks are shared across processes and hosts. In-memory stores and array locks are for tests and single-process use only.

## Console

```php
use GouveaTech\Console\Application;
use GouveaTech\Console\CommandRegistry;
use GouveaTech\Scheduler\Integration\Console\SchedulerCommands;

$registry = new CommandRegistry();
SchedulerCommands::register($registry, static fn (): Scheduler => $scheduler);
exit((new Application($registry->freeze(), '1.0.0'))->run($argv));
```

| Command | Purpose |
|---|---|
| `scheduler:run [--task=ID] [--tenant=T]` | Run due occurrences once (cron entry), or one task now |
| `scheduler:work [--max-ticks=N] [--stop-file=PATH]` | Persistent loop; stops on SIGTERM/SIGINT, Ctrl+C or the stop file |
| `scheduler:list` | Tasks, triggers, zones, policies |
| `scheduler:next [--task=ID] [--count=N] [--from=ISO]` | Next occurrences |
| `scheduler:status [--history=N]` | Cursors, last runs, recent history |
| `scheduler:pause --task=ID [--tenant=T]`, `scheduler:resume` | Pause or resume a task in the shared state |

Exit codes: 0 OK, 1 a task failed, 64 usage, 69 store unavailable, 70 isolation breach, 75 locked (manual run).

Linux cron (`crontab -e`):

```text
* * * * * cd /srv/app && php bin/console scheduler:run >> /var/log/app/scheduler.log 2>&1
```

Windows Task Scheduler (run as the service account, every minute):

```text
schtasks /Create /TN "App\Scheduler" /SC MINUTE /MO 1 /TR "C:\php\php.exe C:\srv\app\bin\console scheduler:run"
```

These are examples to adapt; the package never changes system settings. `scheduler:work` under systemd, Supervisor or a Windows service is described in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Documentation

- [Architecture](docs/ARCHITECTURE.md): contracts, planning, locks, stores, policies, operations.
- [Threat model](docs/THREAT-MODEL.md).
- [AI agent guidance](docs/ai/README.md), [llms.txt](llms.txt).
- [Changelog](CHANGELOG.md), [Security policy](SECURITY.md), [Contributing](CONTRIBUTING.md).

## License

Starting with `v0.2.0`, this package is source-available under the MIT License,
Commons Clause 1.0 and GouveaTech Commercial Integration and Attribution
Addendum 1.0. The terms permit free use, modification and integration in
commercial software and SaaS, while restricting sale of the library itself or
a substantially equivalent derivative. Retain the included copyright,
license and attribution notices. This combined license is not approved by the
Open Source Initiative.

The published `v0.1.0` release remains under its original MIT terms. See
[LICENSE](LICENSE) for the complete terms for this version.
