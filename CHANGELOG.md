# Changelog

## 0.1.0 — 2026-12-24

First stable release. Independent audit GT-FRAMEWORK-046; occurrence ledger bound and independent review in GT-FRAMEWORK-051. See [docs/RELEASE-NOTES-v0.1.0.md](docs/RELEASE-NOTES-v0.1.0.md).

- Added `Schedule`, `TaskBuilder`, `ScheduledTask` and `TaskRegistry` with validated task IDs, tenants, payloads and configuration.
- Added a strict five-field cron parser with macros and documented day-of-month/day-of-week semantics; impossible dates are rejected.
- Added cron, calendar-helper, interval and run-once triggers, time windows and start/end bounds, evaluated in IANA zones with explicit policies for repeated and nonexistent local times; all searches are bounded.
- Added `Scheduler` with per-unit cursors, bounded missed-run policies (`skip`, `latest`, `catchUp`), clock-behind detection, manual runs, pause/resume, next-run and due queries, status and history.
- Added overlap locks per task, tenant or occurrence over `gouveatech/cache` locks, with cooperative renewal and lost-lease reporting; the cursor advances before the lock is released.
- Added `PdoSchedulerStore` (SQLite, MySQL, PostgreSQL) with monotonic cursor upserts, transient-error retries, reconnection through a factory and bounded history; in-memory stores for tests.
- Added `TaskRunner` with handler registries, a PSR-11 resolver, middlewares and isolation guards; tenant and Core scope integrations; queue dispatch with an occurrence idempotency key.
- Added structured scheduler events with PSR-3 and PSR-14 observers.
- Bounded the occurrence ledger of `allowOverlapping()` tasks with `SchedulerOptions::$occurrenceLedgerLimit` (default 1000): behind an unresolved earlier occurrence, later occurrences wait instead of accumulating markers, reported by `TickReport::$ledgerHeld`, `scheduler:run` and the `scheduler.ledger.backpressure` event.
- Added `scheduler:run`, `scheduler:work`, `scheduler:list`, `scheduler:next`, `scheduler:status`, `scheduler:pause` and `scheduler:resume` console commands with signal and stop-file shutdown.
- Added unit, real-process and real-service tests (SQLite, MySQL 8.4, PostgreSQL 17, Redis 7.4) on PHP 8.1–8.5, Ubuntu and Windows.
