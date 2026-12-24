# Security policy

Supported version: 0.1.x, the latest release receives fixes.

Report a security issue privately through the [GitHub security advisory page](https://github.com/gouveatech/scheduler/security/advisories/new). Do not put credentials, production payloads or customer data in an issue.

The scheduler runs only tasks defined in application code: closures, handler names mapped explicitly to handlers or services, or queue dispatches. Nothing read from the state store, the history or console arguments is evaluated, unserialized or passed to a shell. Events, logs, history and console output contain task IDs, tenant IDs, instants, durations, counts and exception class names only: never payloads, exception messages, DSNs, SQL or lock tokens.

Execution is at least once per occurrence, never exactly once: an occurrence interrupted by a crash or a lost lock can run again, so tasks must be safe to repeat. Overlap locks are expiring leases; a task that runs longer than its lock must renew it. In-memory state and array locks give no guarantee across processes. Anyone who can write the state tables, the lock backend or the stop file can pause, block or stop scheduled work.

See [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md) for the full model.
