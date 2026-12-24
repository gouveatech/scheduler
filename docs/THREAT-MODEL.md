# Threat model

## Assets

- The schedule: which code runs, when, for which tenant.
- Shared state, history, occurrence ledger (cursors, pause flags, terminal occurrences) and locks.
- Tenant isolation and the application's Core scopes.
- Secrets reachable by tasks (database credentials, API keys) and payloads.

## Trust boundaries

| Source | Trusted | Notes |
|---|---|---|
| Application code that builds the `Schedule` | yes | Closures, handler names and payloads are defined in code |
| Console arguments | no | Validated against strict patterns; invalid input exits 64 before anything runs |
| State, history and occurrence rows in the database | no | Anyone with write access can pause tasks, move cursors or mark occurrences handled; rows are validated, never executed or unserialized |
| Lock backend | partially | Owner-checked leases; a party who can write the backend can block or steal locks |
| Clock | partially | A wrong clock delays or skips runs; it cannot make finished occurrences repeat |
| Tenant registry | yes | Tenant IDs from tasks are resolved through it; missing or inactive tenants fail the run |

## Threats and mitigations

| Threat | Mitigation |
|---|---|
| Code execution from configuration or store | No `eval`, no `unserialize`, no class names or callables read from the store or arguments. Handlers are looked up in an explicit map; unknown names fail with `TaskHandlerNotFoundException`. |
| Shell injection | The package starts no processes and builds no shell commands. Console arguments are parsed as data. Process tests prove hostile arguments (`;`, `$(...)`, backticks, control characters) exit 64 without side effects. |
| Hostile identifiers | Task IDs `[a-z0-9][a-z0-9._:-]{0,99}`, tenant text `[A-Za-z0-9][A-Za-z0-9._-]{0,127}` or decimal integers, lock prefix and table prefix validated; lock names use a `#` separator so task IDs cannot collide with occurrence suffixes. |
| Malformed or tampered store rows | Strict JSON with a size limit (8 KiB) and a depth limit (4); typed field validation; invalid rows are ignored. Serialized PHP objects in a row are never unserialized (regression test). |
| SQL injection | Prepared statements only; table prefix validated against `[a-z][a-z0-9_]{0,19}`. |
| Duplicate execution or a cursor gap across concurrent instances | Lock per unit or occurrence, state re-read under the lock, final lease renewal, and an idempotent occurrence ledger for out-of-order overlapping completions. Regression coverage proves the earlier gap remains recoverable. |
| Releasing another owner's lock | Cache leases are owner-checked; a failed release is reported as *lock lost* and never forced. |
| Execution storm after an outage | Every missed-run policy is bounded per tick and by age; skipped ranges are handled in capped chunks under the relevant lock; a global `maxRunsPerTick` applies with rotating unit order. |
| Clock manipulation | Cursors never move backwards; a clock behind the cursor runs nothing and is reported once; a clock ahead turns into missed occurrences under the policy. |
| Tenant leakage | Tenant tasks run inside a validated tenant scope; tenant-free tasks must not see a tenant; guards after each run detect leaked tenant or Core scopes and stop the scheduler (exit 70). |
| Secret disclosure | Events, logs, history and console output carry IDs, instants, durations, counts and exception classes only: never payloads, closures, exception messages, DSNs, SQL or lock tokens. Store errors expose only the SQLSTATE and do not chain the driver exception. |
| Denial of service through long tasks | Overlap locks expire; long tasks renew cooperatively. The loop never interrupts a running task; supervisors must allow a stop timeout. |

## Residual risks

- At-least-once, not exactly-once: a crash after task effects and before terminal state is committed can repeat the occurrence. Tasks must be idempotent.
- A task that blocks longer than its lock without renewing can overlap a takeover by another instance.
- A long-lived earlier overlapping occurrence holds its unit at the occurrence ledger limit (bounded storage; later occurrences wait and the scheduler emits `scheduler.ledger.backpressure`). Whoever can keep that occurrence's lease alive can stall the unit; this is reported, not hidden.
- Database or lock-backend administrators can pause, skip or block tasks.
- In-memory state and array locks give no cross-process guarantee; `Scheduler::guarantees()` reports this.
- The stop file must be writable only by the service account: anyone who can create it can stop the loop.
