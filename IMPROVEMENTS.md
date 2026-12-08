# Improvements

Changes made on top of the original task repository, with a short reason.

## Part 1 - Dev infrastructure (no Invoices code)

- Setup: `make setup` works on a fresh clone and on a re-run (the original `start.sh` built the image before `vendor/` existed and stopped silently on macOS re-runs). PostgreSQL replaces SQLite to match production; tests run on a separate `testing` database and refuse to refresh any other.
- Safer local defaults: no committed `APP_KEY` (generated on setup), ports bound to `127.0.0.1` on non-standard numbers.
- Dependencies updated to close 17 known security advisories in Laravel and Symfony (`make audit` is clean). Dependabot proposes weekly Composer, GitHub Actions and Docker image updates (7-day cooldown, majors left for planned upgrades).
- Code quality: `declare(strict_types=1)` in all application code (`app`, `src`, `database`, `tests`); framework files (`bootstrap`, `config`, `public`, `routes`, `artisan`) stay as Laravel ships them. The PHP 8.5 `PDO::MYSQL_ATTR_SSL_CA` deprecation in the DB config is fixed (clean test output).
- Quality gates: Pint, Larastan at PHPStan max level with no baseline, Deptrac so modules talk to each other only through their `Api`, and PHPUnit that fails on deprecations, notices, warnings and risky tests; `make check` runs them all with the tests, and GitHub Actions CI runs the same gates plus `composer audit`, `composer validate` and a gitleaks secret scan of the whole history (actions pinned to commit SHAs, read-only token).
- AI agent setup: tool-agnostic project rules in `AGENTS.md` (imported by `CLAUDE.md`), plus for Claude Code three read-only review agents (general flows, conventions, DDD model and boundaries), skills for domain modeling and static-analysis fixes, and two hooks that only check and never rewrite files.
- Docs: a project README (setup, commands, quality gates, structure); the original task description moved unchanged to `TASK.md`.

## Part 2 - Invoices module

- The Invoices domain (aggregate, value objects, status transitions) has no framework dependency; per-layer Deptrac rules enforce it. The original `StatusEnum` is renamed `InvoiceStatus` (enums take no suffix) and carries the transition table.
- The Invoices migrations moved unchanged into the module and are loaded by its own service provider, so the module owns its schema; changes go into new migrations (moving a file does not re-run it: Laravel records only the file name).
- API writes require an `Idempotency-Key` header: the key is stored in PostgreSQL in the same transaction as the work, so a double click or a retry after a timeout gets the first answer instead of a duplicate.
- Everything under `/api` answers JSON whatever the `Accept` header (before, a plain curl got a redirect on a validation error and an HTML 404).

## Part 3 - Sending and delivery

- Sending records the notification job in an outbox table in the same transaction as the status; a relay publishes it to the Redis queue, so the request never writes to the broker: a notification is not lost between the commit and the queue, and none goes out for a status that did not commit.
- The local stack runs a queue worker and a scheduler next to the app; Redis keeps its data with AOF.
- Cross-cutting code (idempotency, the outbox) lives in `src/Shared/<Component>/` with its own provider and migrations, so `app/` stays empty as in the original repository.
- Failed notifications retry with bounded backoff, then wait in `failed_jobs` for a manual `queue:retry`.
- The delivery webhook moves an invoice to `sent-to-client` through a listener that tolerates repeats, drafts and ids of other modules.

## Part 4 - Lost notifications and the API description

- The outbox records when the worker is done with a job and publishes a job lost in the queue again, once, after a day; a job still not handled after that is logged as an error every hour instead of emailing the customer again.
- An OpenAPI description generated from the code (Scramble, dev only) in `docs/openapi.json`, with a local UI to try the API at `/docs/api`; a test fails when it is stale (D9).

## Noticed, intentionally not changed

- `config/auth.php` names `'App\Models\User::class'` as a quoted string; there is no User model, so it has no effect.
- The Notifications webhook is an unauthenticated `GET`, so anyone can fire `WebhookDeliveredEvent` for any id. The module is a mock and stays as is; the Invoices listener tolerates unknown ids, repeated events and invoices that are not in `sending` (D6).
