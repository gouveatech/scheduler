# Contributing

Thank you for helping. Changes are reviewed against the guarantees in [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) and [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md).

## Setup

```text
composer install
composer run check              # metadata, lint, unit and real-process tests, PHPStan max, audit, example
composer run test:integration   # needs MySQL, PostgreSQL and Redis; see below
php scripts/consumer-check.php  # installs the committed archive in an empty project
```

Integration tests read `GTS_MYSQL_DSN`, `GTS_MYSQL_USER`, `GTS_MYSQL_PASSWORD`, `GTS_PGSQL_DSN`, `GTS_PGSQL_USER`, `GTS_PGSQL_PASSWORD`, `GTS_REDIS_HOST` and `GTS_REDIS_PORT`. A missing service fails the run instead of skipping it. Use disposable databases; tests create and drop their own tables and Redis keys.

## Rules

- Keep the dependency set minimal: `gouveatech/core`, `gouveatech/console`, `gouveatech/cache` and `psr/container`. Integrations stay optional under `src/Integration/`.
- Do not reimplement Queues or Workers; dispatch through `QueueInterface`.
- Never claim exactly-once. Keep the order: lock, re-read state, run, advance the cursor, release.
- Never release or renew a lock that is not owned; never log or record lock tokens, payloads, DSNs or exception messages.
- No `eval`, no `unserialize`, no shell. Cron stays the documented five-field dialect.
- Every policy and loop must stay bounded.
- PHPStan stays at level max without a baseline or ignore comments. Tests use synthetic data only and never skip a mandatory proof; prove concurrency with real processes.
