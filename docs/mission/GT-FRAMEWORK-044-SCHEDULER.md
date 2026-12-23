# GT-FRAMEWORK-044-SCHEDULER — P1: implementation of the Scheduler 0.1.0 candidate

**Retomada**
- Done and proven: candidate in `main`, functional SHA `995918a`; CI 51447809819 14/14 green (PHP 8.1–8.5 × Ubuntu/Windows, real MySQL 8.4, PostgreSQL 17, Redis 7.4, clean consumer on both OSes, Code Audit and git-meta).
- Closed decisions: at-least-once per occurrence; cursor advanced under the lock; no Workers dependency; Cache 0.1.0 locks (no PostgreSQL lock backend: use Redis or MySQL); closed five-field cron dialect.
- Blocker: none.
- Next step: independent audit P2. No tag, no GitHub Release and no Packagist registration were made.

Agent: Claudinho (Claude Code). Repository: https://github.com/gouveatech/scheduler. Package `gouveatech/scheduler`, namespace `GouveaTech\Scheduler`, MIT, PHP `>=8.1 <8.6`.

## Dependencies

| Package | Version (lock) | Role |
|---|---|---|
| gouveatech/core | v0.1.0 | Required: Container scopes (Core integration) |
| gouveatech/console | v0.1.1 | Required: console commands |
| gouveatech/cache | v0.1.0 | Required: locks (`LockManager`, array, file, PDO, Redis backends) |
| psr/container | 2.0.2 | Required: PSR-11 handler resolver |
| gouveatech/queues | v0.1.0 | Optional: `QueueTaskDispatcher` |
| gouveatech/multitenant | v0.1.0 | Optional: tenant middleware and guard |
| gouveatech/logging, gouveatech/events (psr/log, psr/event-dispatcher) | v0.1.0 | Optional: observers |

A clean consumer installs only `gouveatech/cache`, `console`, `core`, `scheduler`, `psr/cache`, `psr/container` and `psr/simple-cache`. No dependency on Workers (still under audit), no cycles, nothing outside the GouveaTech and PSR packages.

## Architecture

The full description is in [docs/ARCHITECTURE.md](../ARCHITECTURE.md). In short:

- **Model:** `Schedule` and `TaskBuilder` → immutable `ScheduledTask` → frozen `TaskRegistry`. A *unit* is a task, or a task × tenant.
- **Triggers:** `CronTrigger` (strict five-field dialect plus macros), calendar helpers built on cron, `IntervalTrigger` (absolute seconds), `OnceTrigger`, `WindowedTrigger` (local window, may cross midnight) and `BoundedTrigger` (start and end). Cron triggers run in the local wall clock of an IANA zone. `AmbiguousTimePolicy` (FIRST by default, LAST, BOTH) and `NonexistentTimePolicy` (RUN_AT_TRANSITION by default, SKIP) handle the daylight-saving cases. Every search is bounded and capped at 9999-12-31.
- **A tick:**
  1. Each unit has a monotonic cursor. The first time a unit is seen, the cursor is set to now − 60 s and persisted.
  2. The tick plans the occurrences in (cursor, now] under the missed-run policy.
  3. For each occurrence: take the lock, re-read the state under the lock, run, advance the cursor while the lock is still held, release, record.
- **Missed runs:** `skip(120)` by default, `latest()` and `catchUp(maxRuns, maxAge)`. All are bounded; a skipped range is counted with a cap of 1000 and recorded once; at most 100 runs per tick. When the clock is behind the cursor, nothing runs and `scheduler.clock.behind` is emitted once.
- **Locks:** one lock per unit (the default, which prevents overlap) or one per occurrence (`allowOverlapping`), with a tenant in the unit key. Renewal is cooperative through `TaskContext::renewLock()`. A failed renewal or release is reported as *lock lost* and the lock is never forced. Lock tokens are never exposed.
- **Stores:**
  - `PdoSchedulerStore` serves SQLite, MySQL and PostgreSQL. The cursor is a conditional upsert that never moves backwards. Transient errors are retried and a lost connection is rebuilt through the factory. Error messages carry only the SQLSTATE. History is bounded and stored as strict JSON with no `unserialize`.
  - The in-memory stores declare `sharedAcrossProcesses() = false`, and `Scheduler::guarantees()` exposes this.
- **Execution:**
  - `TaskRunner` takes a closure, a handler from an explicit registry, a PSR-11 service mapped by name, or a dispatch to Queues. A dispatch carries the idempotency key `gts1-…` derived from the occurrence.
  - Tenant and Core scope middlewares wrap the run. Guards after each run stop the scheduler with exit 70 if a scope leaked.
- **Observability:** 13 event types. The PSR-3 and PSR-14 observers are optional, and a failing observer is isolated from the run.
- **Console:** `scheduler:run`, `scheduler:work`, `scheduler:list`, `scheduler:next` and `scheduler:status`, plus `scheduler:pause` and `scheduler:resume`.
  - Exit codes: 0, 1, 64, 69, 70 and 75.
  - Stop: SIGTERM and SIGINT through pcntl; Ctrl+C and Ctrl+Break on Windows; `--stop-file` on every platform.

Public contracts (`src/Contract`): `ClockInterface`, `SleeperInterface`, `TriggerInterface`, `TaskHandlerInterface`, `TaskHandlerResolverInterface`, `TaskMiddlewareInterface`, `IsolationGuardInterface`, `TaskDispatcherInterface`, `TaskLockInterface`, `TaskLockProviderInterface`, `TaskStateStoreInterface`, `ExecutionHistoryInterface`, `SchedulerObserverInterface` and `SignalHandlerInterface`. The mission's list (Scheduler, Schedule, ScheduledTask, TaskRegistry, Trigger, TaskRunner, TaskResult, Clock, Lock, ExecutionHistory, ExecutionPolicy, SchedulerObserver) maps to these types as tabled in the architecture document.

## Decisions

1. **The cursor moves before the lock is released.** With six real processes on SQLite locks, the first version (release, then advance) ran one per-tenant occurrence twice. The order was corrected and the regression `testTheCursorMovesBeforeTheLockIsReleased` fails on the old order.
2. **The cursor is persisted on first sight.** Without it, a unit that never ran had no starting point, and `latest` and `catchUp` never recovered anything.
3. **Lock names use a `#` separator before the occurrence suffix**, so a task ID containing `:` cannot collide with another task's occurrence lock.
4. **Exactly-once is not promised.** Overlap prevention is a lease. A run that outlives its lock without renewing can overlap a takeover, and this is documented.
5. **PostgreSQL locks are not offered.** Cache 0.1.0 has no PostgreSQL lock backend, so a PostgreSQL state store is combined with Redis or MySQL locks (proven in the CI).

## Defects found and fixed during the mission

| Defect | Evidence | Fix | Regression test |
|---|---|---|---|
| Duplicate run between instances | 6 real processes, SQLite locks | Advance the cursor under the lock | `SchedulerTest::testTheCursorMovesBeforeTheLockIsReleased`, process scenarios |
| `latest` and `catchUp` never recovered a unit that had never run | unit test | Persist the first-sight cursor | `SchedulerTest` |
| Lock name collision between `a:b` and an occurrence suffix | unit test | `#` separator | `SchedulerTest` |
| Occurrences after year 9999 | unit test | `MAX_TIMESTAMP` | `TriggersAndBuilderTest`, `CronTriggerTest` |
| Cron rejected tabs between fields | unit test | Accept `\t` | `CronExpressionTest` |
| The installed example did not find the consumer's autoloader | `scripts/consumer-check.php` | Look up both paths | consumer check (CI, Ubuntu and Windows) |
| **PostgreSQL:** after `pg_terminate_backend` the store kept the dead connection (pdo_pgsql reports SQLSTATE HY000) | CI 51446533165, `PgsqlStoreTest::testAFactoryReconnectsAfterTheServerTerminatesTheBackend` | 57P01–57P03 count as a lost connection; for errors that do not say, a `SELECT 1` probe decides | that test, green in CI 51447809819, plus `testAPermanentErrorOnALiveConnectionNeitherReconnectsNorIsMasked` on all 3 dialects |

## Tests and assertions

| Suite | Where | Result |
|---|---|---|
| Unit and real processes (`phpunit.xml.dist`) | local PHP 8.5.x, Windows | 235 tests, 2793 assertions, OK |
| Same suite | local PHP 8.1.25, Windows | 235 tests, 2793 assertions, OK |
| Same suite plus PHPStan, lint, validate, audit and demo (`composer run check`) | CI: PHP 8.1, 8.2, 8.3, 8.4, 8.5 × Ubuntu and Windows | 10/10 green |
| Real services (`phpunit.integration.xml.dist`, `failOnSkipped`) | CI Ubuntu, PHP 8.5, MySQL 8.4, PostgreSQL 17, Redis 7.4 | 37 tests, green. The previous run (35 tests, 264 assertions) failed one test, which was fixed. The log of the green job does not open without signing in, so the new assertion count was not read. |

Coverage includes:

- **Cron:** valid, invalid and dialect extensions, the day-of-month/day-of-week OR rule, 29 February.
- **Calendar and time:** month and year limits; daylight saving in America/New_York and Europe/London (ambiguous and nonexistent times under every policy), plus America/Sao_Paulo (no daylight saving since 2019); windows crossing midnight; start and end bounds.
- **Planning:** next occurrence, missed runs and bounded backlog.
- **Execution:** handlers and failures, Queues dispatch with the real public package (tenant included).
- **Isolation:** tenant scopes, Core scopes and breach detection.
- **Console:** console commands and hostile arguments.
- **Stores:** tampered rows, never unserialized.

Real processes (`tests/Support/ProcessScenarios.php`; file and SQLite locks locally; MySQL+MySQL, PostgreSQL+Redis and SQLite+Redis in the CI):

1. Six concurrent instances: each occurrence runs once.
2. An instance killed (`proc_terminate` 9) while holding a lock is recovered after the lock expires.
3. A lease lost without renewal is reported (exit 75 or a *lock lost* record) and the new owner keeps its lock.
4. Renewal keeps other instances out.
5. `scheduler:work` stops on SIGTERM (POSIX) or the stop file (Windows), and a restart continues from the cursor without repetition.
6. Hostile arguments (`;`, `$(...)`, backticks, control characters) exit 64 and create no file.

## Quality

- **PHPStan:** level max over `src`, `tests` and `examples`, with no baseline and no ignore comments. No errors.
- **Lint and Composer:**
  - lint: 124 files;
  - `composer validate --strict`: valid;
  - `composer audit`: no advisories, locally and in the CI.
- **Clean consumer:** `scripts/consumer-check.php` installs the `git archive` of HEAD (export-ignore applied) with stable dependencies only.
  - It checks the distributed file set and the minimal dependency set.
  - It runs a real smoke test: SQLite state, file locks, persistence across instances and `scheduler:next`.
  - Then it adds the optional integrations, loads them and runs the example.
  - Autoload: standard and authoritative class map, both passing locally and in the CI on Ubuntu and Windows.
- **Code Audit:** `gtaudit.py scan --changed` reported 0 findings on every commit; the CI job runs pinned gtaudit v1.1.0.
- **git-meta:** 0 findings, locally (`policy.json`) and in the CI.

## CI

| Run | SHA | Result |
|---|---|---|
| 51446533165 | `ef43fc6` | 13/14. The real-services job failed on the PostgreSQL reconnect (the defect above). |
| 51447809819 | `995918a` (functional SHA) | 14/14 green |

## Commits

- `8695ea0` feat: add the GouveaTech Scheduler 0.1.0 candidate
- `ef43fc6` fix(examples): find the autoloader from an installed package
- `995918a` fix(store): reconnect when PostgreSQL drops the connection
- this report (`docs(mission)`)

## Real limitations

- Delivery is at least once per occurrence, not exactly once. Tasks must be idempotent; the queue idempotency key covers the enqueue, not the handler's effects.
- Locks are leases. A task blocked longer than its lock without renewing can overlap a takeover.
- Cache 0.1.0 has no PostgreSQL lock backend. Redis Cluster was not tested.
- MySQL, PostgreSQL and Redis were proven only in the CI (Ubuntu, PHP 8.5). Locally there is only MariaDB 10.4, and creating databases or servers needs authorization.
- Planning depends on the host clock. A host whose clock is behind does nothing until it catches up, so the hosts must be synchronised.
- Windows has no SIGTERM. A process without a console stops through `--stop-file`.
- The assertion count of the green CI integration job was not read (the log needs a signed-in session).
- I did not verify the NTFS owner of the files created and saw no permission anomaly.

## Out of scope (not done)

No Notifications, administration panel, orchestrator or changes to Workers or Queues. No production changes, no tag, no GitHub Release and no Packagist registration.
