# Architecture

## Scope

The scheduler decides **when** a task occurrence is due, makes sure concurrent scheduler instances do not run the same occurrence twice while they share state and locks, runs it (inline or by dispatching it to `gouveatech/queues`) and records what happened. It does not consume queues (that is `gouveatech/workers`), does not send notifications and is not a distributed orchestrator.

## Contracts

| Concept | Type |
|---|---|
| Scheduler | `Scheduler` (`runDue`, `runNow`, `work`, `due`, `nextRuns`, `status`, `pause`, `resume`, `history`, `guarantees`) |
| Schedule | `Schedule` (builder, default zone) and `TaskBuilder` |
| ScheduledTask | `Task\ScheduledTask` (immutable, validated), `Task\TaskId`, `Task\TaskTenant`, `Task\TaskAction`, `Task\Payload` |
| TaskRegistry | `Task\TaskRegistry` (frozen map of tasks, rejects duplicates) |
| Trigger | `Contract\TriggerInterface`: `Trigger\CronTrigger`, `IntervalTrigger`, `OnceTrigger`, decorated by `WindowedTrigger` (time window) and `BoundedTrigger` (start and end) |
| TaskRunner | `Execution\TaskRunner` with `Contract\TaskHandlerResolverInterface`, `TaskDispatcherInterface`, `TaskMiddlewareInterface`, `IsolationGuardInterface` |
| TaskResult | `Execution\TaskResult`, `TaskStatus`, `ExecutionRecord` |
| Clock | `Contract\ClockInterface`: `Clock\SystemClock` (UTC), `Clock\ManualClock` (tests) |
| Lock | `Contract\TaskLockProviderInterface`, `TaskLockInterface`: `Lock\CacheLockProvider` over `gouveatech/cache` `LockManager` |
| State | `Contract\TaskStateStoreInterface`: `Store\PdoSchedulerStore`, `Store\InMemoryStateStore` |
| Occurrence ledger | `Contract\OccurrenceLedgerInterface`: built-in stores keep terminal occurrences until the cursor passes them |
| ExecutionHistory | `Contract\ExecutionHistoryInterface`: `Store\PdoSchedulerStore`, `Store\InMemoryExecutionHistory` |
| ExecutionPolicy | `Task\MissedRunPolicy`, `Time\AmbiguousTimePolicy`, `Time\NonexistentTimePolicy`, overlap (`withoutOverlapping` / `allowOverlapping`), `SchedulerOptions` |
| SchedulerObserver | `Contract\SchedulerObserverInterface`, `Event\SchedulerEvent`, `SchedulerEventType` |

All collaborators are passed to constructors. There is no global state, no static registry and no service locator; `Internal\*` is not public API.

## Cron dialect

Five fields: minute (0–59), hour (0–23), day of month (1–31), month (1–12 or `JAN`–`DEC`), day of week (0–7 or `SUN`–`SAT`, 0 and 7 are Sunday). Items: `*`, `*/step`, `n`, `a-b`, `a-b/step`, comma lists. Names are case-insensitive. Ranges never wrap. Macros: `@yearly`, `@annually`, `@monthly`, `@weekly`, `@daily`, `@midnight`, `@hourly`. Spaces and tabs separate fields.

Not accepted: seconds or year fields, `?`, `L`, `W`, `#`, `@reboot`, wrapping ranges, values out of range, impossible dates (`0 0 31 2 *`, `0 0 30 2 *`).

**Day of month and day of week.** A field is *unrestricted* only when it is exactly `*`. If both are restricted, a day matches when either field matches (POSIX and Vixie cron). If only one is restricted, only that one applies. Unlike Vixie cron, `*/2` counts as restricted. `0 0 29 2 *` is accepted and runs in leap years only.

## Time

All instants are `DateTimeImmutable`; the store keeps microseconds in UTC. Cron and calendar triggers are evaluated in the local wall clock of the task's IANA zone (default: the schedule zone, default `UTC`).

- **Repeated local times** (end of daylight saving): `AmbiguousTimePolicy::FIRST` (default) runs at the earlier instant, `LAST` at the later one, `BOTH` at both. An hourly or every-minute cron in the repeated hour therefore runs once per wall-clock slot by default.
- **Nonexistent local times** (start of daylight saving): `NonexistentTimePolicy::RUN_AT_TRANSITION` (default) runs once at the instant the clocks jump; `SKIP` does not run that day.
- **Intervals** (`every`) count absolute seconds from an anchor (default the Unix epoch), so they are unaffected by daylight saving.
- **Bounded search.** The next-occurrence search walks local days, skips months and days that cannot match and stops after a horizon long enough for 29 February in any century. Occurrences beyond 9999-12-31 are not produced. `nextRuns()` returns at most 100 occurrences.

## A tick

`runDue()` reads the clock once and, for each enabled unit (a task, or a task × tenant):

1. Load the unit's cursor. On first sight the cursor is set to `now - firstRunLookbackSeconds` (60 s) and persisted, so a newly deployed task runs the occurrence of the current minute but nothing older.
2. If the clock is behind the cursor, do nothing and emit `scheduler.clock.behind` once.
3. Plan the occurrences in `(cursor, now]` with the missed-run policy. Skips are processed in chunks bounded by `skippedCountCap` (1000 by default); remaining skips and runs wait for later ticks.
4. Before a skipped range moves the cursor, acquire the unit lock or the relevant occurrence locks. A held lock leaves that occurrence pending.
5. For each run: take the lock, re-read state under the lock, run, confirm lease ownership, and then move the cursor while still holding the lock. For `allowOverlapping`, terminal occurrences are recorded in the ledger and the cursor moves only across a contiguous handled prefix. A unit runs or marks only occurrences among the first `occurrenceLedgerLimit` after its durable cursor; the rest wait (backpressure).
6. Stop after `maxRunsPerTick` (100) runs; the rest waits for the next tick. Unit order rotates by minute bucket across fresh `scheduler:run` processes and by tick within a persistent worker, so one backlogged unit cannot monopolize repeated budgets.

The cursor is advanced before the lock is released. A regression test proves that releasing first lets another instance repeat the occurrence (found with six real processes during development).

### Locks

- `withoutOverlapping()` (default): one lock per unit (`prefix:unit`). A run of the task never overlaps another run of the same task and tenant while the lock is held, and a held lock blocks the unit's later occurrences for that tick.
- `allowOverlapping()`: one lock per occurrence (`prefix:unit#occurrence`). Different occurrences may run in parallel; the same occurrence does not.
- `allowOverlapping()` requires a state store implementing `OccurrenceLedgerInterface`. The ledger retains later completions until earlier occurrences finish or are skipped, so a process crash cannot make an out-of-order cursor jump lose the earlier occurrence. The built-in PDO and in-memory stores implement it.
- The ledger is bounded per unit by `SchedulerOptions::$occurrenceLedgerLimit` (1 to 100 000, default 1000). Admission is checked against the cursor re-read from the store just before admitting (in the tick and in the skip step): the cursor only moves forward, so a stale reading can only be stricter, and every marker written by any process lies within the limit of the durable cursor. Markers at or behind the cursor are pruned on every overlapping tick. When the limit holds occurrences back, or a capped skipped range is blocked by the unresolved occurrence, the unit is listed in `TickReport::$ledgerHeld`, the tick counts as lock-blocked (the work loop waits `lockRetrySeconds`, it does not spin) and `scheduler.ledger.backpressure` is emitted when the unit becomes held (once per process, cursor and held episode), naming the unresolved occurrence. A unit is also held when nothing could run because the earliest occurrence is locked elsewhere while more is due. The ledger limit must be at least the `maxRuns` of every overlapping task; a smaller limit is rejected. Held occurrences stay pending; nothing is deleted to make room.
- Manual runs (`runNow`, `scheduler:run --task`) take the unit lock without overlap, or a unique manual lock, and never move the cursor.
- Locks come from `gouveatech/cache`: `ArrayLockBackend` (one process), `FileLockBackend` (processes on one host), `PdoLockBackend` (SQLite on one host, MySQL across hosts), `RedisLockBackend` (across hosts). Cache 0.1.0 has no PostgreSQL lock backend: with PostgreSQL state use Redis or MySQL locks.
- Release and renewal are owner-checked by Cache: a lock taken by another owner after expiry is never released. Lock tokens never appear in events, logs or records.
- Locks expire (`lockSeconds`, default 300). A task that may run longer calls `$context->renewLock()`; if renewal or release fails the result is marked *lock lost* and the run is reported. This is overlap prevention, not a guarantee of single execution: a run that outlives its lock while another instance takes over can overlap.

### Delivery

At least once per occurrence, never exactly once. An occurrence that completed and was confirmed under its lease is not run again by instances sharing the built-in state. An occurrence interrupted by a crash, a lost lease, or a store failure before its terminal marker can run again. A task effect followed by lease loss may therefore be repeated. Tasks must be idempotent. Queue dispatches carry `idempotencyKey = occurrenceKey()` (`gts1-` + 48 hex characters, derived from task, tenant and occurrence), so Queues can collapse duplicates of the enqueue; that is not idempotency of the handler's own effects.

### Missed runs

| Policy | Behaviour | Bound |
|---|---|---|
| `skip(tolerance = 120, maxRuns = 10)` (default) | runs occurrences at most `tolerance` s late, skips older ones in bounded chunks | `maxRuns` per tick |
| `latest()` | runs only the most recent due occurrence after older skips have been handled in bounded chunks | 1 per tick |
| `catchUp(maxRuns = 10, maxAge = 86400)` | runs pending occurrences oldest first if at most `maxAge` s old | `maxRuns` per tick |

After a restart the cursor continues from the store: with persistent state nothing finished is repeated and missed occurrences follow the policy. With in-memory state a restart starts from the first-run lookback. If the clock jumps forward the gap is treated as missed occurrences; if it jumps back nothing runs until it passes the cursor again.

## Stores

`PdoSchedulerStore` implements state, history and the occurrence ledger over SQLite, MySQL 8.4 and PostgreSQL 17 (`initializeSchema: true` creates three tables with the configured prefix). The cursor update is a conditional upsert that never moves backwards; it is atomic per row on the three dialects. Idempotent operations retry transient errors (deadlock, busy, serialization); a lost connection is rebuilt once through the connection factory closure. A lost connection is recognised by SQLSTATE class 08, PostgreSQL 57P01–57P03, MySQL 2002/2006/2013, or, when pdo_pgsql reports generic HY000, by a `SELECT 1` probe on the same connection. Operations inside a caller-owned transaction are never retried, probed or reconnected. History insertion is attempted once because replay after an uncertain insert could duplicate a record; a failed write may leave history uncertain, while state and ledger determine scheduling. Error messages carry only the SQLSTATE: never the DSN, SQL or exception message.

History is limited to `retention` records per unit (default 100). Records are strict JSON (8 KiB, depth 4) and are validated when read; rows that fail validation are ignored and nothing is unserialized.

`InMemoryStateStore` and `InMemoryExecutionHistory` say `sharedAcrossProcesses() = false`; `Scheduler::guarantees()` exposes this so an application can refuse to start several instances on volatile state.

## Execution and isolation

`TaskRunner` resolves the action: a closure, a handler from `TaskHandlerRegistry` or `Integration\Core\ContainerTaskHandlerResolver` (explicit map from handler name to service ID), or a dispatch through `TaskDispatcherInterface` (`Integration\Queues\QueueTaskDispatcher`). Nothing from the store or configuration is ever evaluated as code.

Middlewares wrap the run: `Integration\Multitenant\TenantContextMiddleware` resolves the tenant through the registry (missing or inactive tenants fail the run without calling the task) and `Integration\Core\CoreScopeMiddleware` runs the task in a Core scope. Guards run after every task: `TenantScopeGuard` and `CoreScopeGuard` check that no tenant or Core scope leaked; a breach is recorded and `IsolationBreachException` stops the scheduler (exit 70) before anything else runs. A failed run records the exception class only.

## Observability

Events (`SchedulerEventType`): `scheduler.task.started`, `.completed`, `.failed`, `.skipped`, `.dispatched`, `scheduler.lock.unavailable`, `scheduler.lock.lost`, `scheduler.occurrence.recovered`, `scheduler.clock.behind`, `scheduler.ledger.backpressure`, `scheduler.store.unavailable`, `scheduler.isolation.breach`, `scheduler.started` and `scheduler.stopped`. `SchedulerEvent::toArray()` carries IDs, occurrence, durations, counts and exception classes: never payloads, closures, lock tokens or messages. `Integration\Logging\LoggerObserver` (PSR-3) and `Integration\Events\EventDispatcherObserver` (PSR-14) are optional; an observer that throws is isolated and counted.

## The work loop

`work(StopToken)` ticks, then sleeps until the next due occurrence (at least 200 ms, at most `maxIdleSeconds` = 60, `lockRetrySeconds` = 5 when a lock was held). A store failure backs off 1, 2, 4 … 60 s. The token is checked between occurrences; a running task is never interrupted. Stop sources: SIGTERM/SIGINT through pcntl (POSIX), the console control handler on Windows (Ctrl+C and Ctrl+Break), and `--stop-file` (create the file to stop; works everywhere, including Windows services without a console). Windows has no SIGTERM.

## Operations

- **cron (Linux):** `* * * * * cd /srv/app && php bin/console scheduler:run`. Runs that overlap a slow previous run are safe: the locks and the cursor handle them.
- **Windows Task Scheduler:** a task every minute running `php.exe bin\console scheduler:run`, "do not start a new instance" optional.
- **systemd:** `ExecStart=/usr/bin/php /srv/app/bin/console scheduler:work`, `KillSignal=SIGTERM`, `TimeoutStopSec` longer than the longest task, `Restart=on-failure`.
- **Supervisor:** `command=php bin/console scheduler:work`, `stopsignal=TERM`, `stopwaitsecs` longer than the longest task.
- **Windows service wrapper:** `scheduler:work --stop-file=C:\srv\app\var\scheduler.stop`; stop by creating the file.

These are examples; the package never installs or changes system services or crontabs.

## Limitations

- Exactly-once is not provided; tasks must be idempotent.
- Locks are leases; a task that blocks longer than its lock without renewing can overlap a takeover.
- With `allowOverlapping()`, an earlier occurrence that never resolves (its owner keeps renewing the lease) holds the unit at the ledger limit: later occurrences wait and, under `skip` or `latest`, may age into skipped records once the gap closes. The table stays bounded; the unit's progress does not, by design, outrun the unresolved occurrence. Monitor `scheduler.ledger.backpressure`.
- No PostgreSQL lock backend in Cache 0.1.0; no Redis Cluster testing.
- Planning uses the scheduler host's clock; hosts must be synchronised (NTP). A host whose clock is behind does nothing until it catches up.
- No sub-minute cron; use `every(seconds)` for that.
