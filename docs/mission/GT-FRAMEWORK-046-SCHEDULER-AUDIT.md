# GT-FRAMEWORK-046-SCHEDULER-AUDIT — P2 independent audit

**Retomada**
- Done and proven: local checks passed and functional commit `7cc433118288b48fc8d16a03a3889bd0c139bed6` passed CI run `51467630429` (14/14 jobs).
- Closed decisions: at-least-once effects; no exactly-once claim; overlapping tasks require an occurrence ledger; the existing Cache and other published dependencies were not changed.
- Blocker: none. Local Composer audit could not reach Packagist through the configured proxy; the online CI audit passed.
- Next step: commit and push this report, then confirm the report commit's CI.

Repository: `https://github.com/gouveatech/scheduler`  
Package: `gouveatech/scheduler`  
Functional P1 baseline: `995918a82ffc47edd84b8f4cc19221bec0bc13bd`  
P1 report HEAD: `4f07f8d247f57261a630c6a82fec04edb5805024`  
Functional audit commit: `7cc433118288b48fc8d16a03a3889bd0c139bed6`  
Release/tag/Packagist actions: none (out of scope for this audit).

## Scope and method

This P2 audit reused the P1 implementation and CI evidence. It concentrated on adversarial recovery, lease loss, overlapping occurrence ordering, capped skip ranges, PDO reconnect and transaction behavior, timezone boundaries, repeated scheduler ticks, and real child processes. It did not repeat the full P1 audit mechanically and did not modify published dependencies.

## Findings and corrections

| Finding | Reproduction / evidence | Correction | Regression evidence |
|---|---|---|---|
| Fixed-offset zones can return `false` from `DateTimeZone::getTransitions()` | Cron planning for a fixed-offset zone entered transition logic that assumed an array | Handle the no-transition result and retain the zone's fixed offset | `CronTriggerTest` fixed-offset regression |
| Cron month stepping through `gmmktime()` misinterpreted years 1–100 | Year-boundary trigger queries exposed PHP's special handling of low years | Step calendar months with UTC `DateTimeImmutable`; clamp reverse searches to the public maximum timestamp | `CronTriggerTest` year 1 and year 9999 cases |
| A capped skip calculation could move planning past skipped work not yet handled | A long outage with a backlog beyond `skippedCountCap` reproduced cursor loss across chunks | Return and process each bounded skipped chunk; defer the latest run until all preceding skipped chunks are handled | `SchedulerTest` bounded backlog and skip-lock regressions |
| Overlapping completions could move the cursor past an unfinished earlier occurrence | Interleaved scheduler runs and a real-process kill left a recoverable gap while later occurrences completed | Add an idempotent occurrence ledger to the built-in stores; advance only through a contiguous handled prefix; recover marker-before-cursor crashes | `SchedulerTest` out-of-order and crash-window cases; `ProcessScenarios` kills the earlier process and verifies later occurrences do not repeat |
| A terminal marker could remain in the ledger after the cursor was durable | Simulated process death between cursor advance and ledger pruning | Prune markers at or behind the stored cursor on each overlapping tick | `testOverlappingLedgerPrunesRowsLeftBehindAfterCursorAdvance` |
| A non-overlapping task could run a recent occurrence after the preceding skip range failed to acquire its unit lease | A provider that refuses the first acquisition and permits the next one let the recent run jump the unrecorded skip range | Defer that unit's run list when its skip range is blocked | `testBlockedSkippedRangeDoesNotRunANewerOccurrenceAfterAOneTimeLockFailure` |
| A custom `maxIdleSeconds` could alias consecutive minute cron processes to one run-budget rotation slot | Two fresh schedulers with a one-run budget and a 30-second idle limit selected the same first unit across adjacent minute ticks | Use a minute bucket for fresh `scheduler:run` processes; retain the per-instance tick sequence for persistent workers | `testGlobalRunBudgetRotatesAcrossFreshMinuteProcessesWithCustomIdleLimit` |
| Reconnection probing or replay inside caller transactions could hide a PostgreSQL transaction failure; retrying an uncertain history insert could duplicate history | PostgreSQL integration regression drops a table inside a caller transaction, then checks that the failed statement remains in that transaction; history writes are non-retryable | Detect caller-owned transactions before the operation and never probe, reconnect or replay there; do not retry uncertain history writes; keep idempotent state/ledger retries | `PgsqlStoreTest` transaction regression and store conformance ledger tests; MySQL/PostgreSQL integration jobs in CI |

## Local verification

| Check | Result |
|---|---|
| PHPUnit, PHP 8.5.13, Windows | 249 tests, 2,860 assertions, OK; includes real child-process scenarios |
| PHPStan maximum (`vendor/bin/phpstan analyse --no-progress --memory-limit=1G`) | No errors |
| PHP lint | 125 PHP files clean |
| `composer validate --strict` | Valid |
| `php examples/demo.php` | Passed |
| `git diff --check` | Passed; Git reported only the existing CRLF-to-LF normalization notice for two edited PHP files |
| Code Audit `scan --changed` | 0 findings across 18 changed files |
| Composer online audit | Not established locally: the configured proxy could not connect to Packagist. The official CI contains the online audit step; its final result is recorded below. |

Real MySQL/PostgreSQL/Redis credentials and service endpoints were not configured in the local environment. Local test results therefore do not claim those service integrations. The official workflow is the evidence for those services and the PHP 8.1–8.5 Ubuntu/Windows matrix.

## CI

Workflow: `Scheduler CI`, run `51467630429`, triggered by the functional commit above. The workflow defines 14 jobs: ten PHP 8.1–8.5 Ubuntu/Windows quality jobs, one real MySQL 8.4/PostgreSQL 17/Redis 7.4 integration job, two clean Composer consumer jobs, and one Code Audit/git-meta job.

**Result:** run `51467630429` completed successfully, 14/14 jobs green. This confirms the PHP 8.1–8.5 Ubuntu/Windows quality matrix, online Composer audit, real MySQL 8.4/PostgreSQL 17/Redis 7.4 integrations, clean Composer consumers on both operating systems, and Code Audit/git-meta for the functional commit.

## Limitations and residual risks

- Delivery is at-least-once. A crash after task effects and before its terminal marker can repeat effects; task handlers must be idempotent. No exactly-once guarantee is claimed.
- Locks are leases. A task that outlives its lease without successful cooperative renewal can overlap a takeover; final lease confirmation prevents the old owner from advancing state after loss.
- `allowOverlapping()` requires a state store implementing `OccurrenceLedgerInterface`. The built-in PDO and in-memory stores implement it; custom stores must provide durable, atomic, idempotent marking appropriate to their deployment.
- Later terminal markers remain while an earlier overlapping occurrence is unresolved. A permanently open gap can grow the correctness ledger; history retention does not cap this table. Operational monitoring and finite task/lease behavior remain necessary.
- The local environment did not have real service endpoints and its proxy blocked Packagist; the successful CI run above closes those audit checks.
- Existing platform limitations remain: no PostgreSQL lock backend in Cache 0.1.0, and no Redis Cluster validation. No exactly-once, physical deployment, or production behavior was claimed or tested.

## Verdict

**APROVADO PARA RELEASE.** All 14 jobs in functional CI run `51467630429` passed, including online audit and real-service integration. This is an audit verdict only; this mission did not create a tag, GitHub Release, or Packagist version.
