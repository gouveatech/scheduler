# gouveatech/scheduler v0.1.0

First stable release of the GouveaTech task scheduler for PHP 8.1–8.5 (MIT). It runs tasks on five-field cron expressions, calendar helpers, intervals and run-once triggers, in IANA time zones, with overlap locks over `gouveatech/cache` and bounded missed-run policies.

## Highlights

- `Schedule`, `TaskBuilder` and `TaskRegistry` with validated task IDs, tenants, payloads and configuration; a strict five-field cron dialect with macros; windows, start and end bounds.
- Explicit policies for repeated and nonexistent local times around daylight-saving changes.
- Per-unit cursors that only move forward; `skip`, `latest` and `catchUp` missed-run policies, all bounded; clock-behind detection; pause and resume; next-run, due, status and history queries.
- Overlap locks per task, tenant or occurrence with cooperative renewal (`TaskContext::renewLock()`), lost-lease reporting and final lease confirmation before state moves.
- `allowOverlapping()` tasks use an occurrence ledger, so out-of-order completions never move the cursor past an unfinished earlier occurrence. The ledger is bounded per unit by `SchedulerOptions::$occurrenceLedgerLimit` (default 1000). Behind an unresolved earlier occurrence, later occurrences wait instead of accumulating markers; the unit is reported in `TickReport::$ledgerHeld`, by `scheduler:run` and by the `scheduler.ledger.backpressure` event. Nothing is discarded.
- `PdoSchedulerStore` for SQLite, MySQL 8.4 and PostgreSQL 17 with monotonic cursor upserts, transient-error retries, reconnection through a factory and bounded history.
- Handler registries, a PSR-11 resolver, middlewares, tenant and Core scope guards, optional queue dispatch with an occurrence idempotency key, PSR-3 and PSR-14 observers.
- `scheduler:run`, `scheduler:work`, `scheduler:list`, `scheduler:next`, `scheduler:status`, `scheduler:pause` and `scheduler:resume` console commands.

## Guarantees and limits

- Execution is **at-least-once** per occurrence, never exactly-once: tasks must be safe to repeat.
- Locks are leases. A task that blocks longer than its lease without renewing can overlap a takeover.
- An earlier overlapping occurrence whose owner keeps renewing its lease holds its unit at the ledger limit. Storage stays bounded; the unit does not progress past that occurrence until it finishes or is skipped.
- Cache 0.1.0 has no PostgreSQL lock backend: with PostgreSQL state, use file, SQLite, MySQL or Redis locks. Redis Cluster is not tested.
- Planning uses the host clock; hosts must be synchronised.

## Verification

- Independent audit GT-FRAMEWORK-046 approved functional commit `7cc4331`. Release mission GT-FRAMEWORK-051 bounded the occurrence ledger, which the audit had left as an operational limitation, and had that change reviewed independently before tagging. Released functional commit: `97e3537605d5cab86297710c678389fe9709a516`.
- CI: PHP 8.1–8.5 on Ubuntu and Windows, real MySQL 8.4, PostgreSQL 17 and Redis 7.4, real concurrent processes (killed processes, lock expiry and loss, ledger backpressure), PHPStan max, a clean Composer consumer, Code Audit and Git metadata.

## Requirements

`php >=8.1 <8.6`, `gouveatech/core ^0.1.0`, `gouveatech/console ^0.1.1`, `gouveatech/cache ^0.1.0`, `psr/container ^2.0`. Queues, Multitenant, Logging and Events integrations are optional.
