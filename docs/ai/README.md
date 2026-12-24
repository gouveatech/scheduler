# Guidance for AI agents

Read [../ARCHITECTURE.md](../ARCHITECTURE.md) and [../THREAT-MODEL.md](../THREAT-MODEL.md) before changing code.

## Invariants

1. A tick handles an occurrence in this order: lock, re-read state under the lock, run, advance the cursor, release, record. Never release before the cursor moves.
2. Cursors never move backwards (conditional upsert in every dialect).
3. Every planning loop, search and policy is bounded (`maxRunsPerTick`, `maxRuns`, `maxAge`, skipped-count cap, occurrence ledger limit, search horizon, year 9999). Never free ledger space by deleting markers ahead of the cursor: hold occurrences back instead.
4. Locks are released and renewed only by their owner; failures are reported as *lock lost*, never forced.
5. Nothing from the store, history or arguments is executed, unserialized or passed to a shell.
6. Events, logs and records carry no payloads, messages, DSNs, SQL or lock tokens.
7. Tenant tasks run inside a validated tenant scope; guards stop the scheduler on a leaked tenant or Core scope.
8. The cron dialect is closed: no `L`, `W`, `#`, `?`, seconds or years.

## When changing code

- Add a regression test that fails on the old code. Concurrency changes need a real-process test (`tests/Support/ProcessScenarios.php`), not only in-memory tests.
- Keep PHPStan at level max with no baseline and no ignore comments.
- Keep dependencies minimal; integrations stay optional under `src/Integration/`.
- Do not claim exactly-once, distributed guarantees for in-memory components, or signal parity between POSIX and Windows.
- Use synthetic data only.
