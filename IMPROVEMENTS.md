# Improvements

Changes made on top of the original task repository, with a short reason. The decisions behind them are in [docs/decisions.md](docs/decisions.md).

## Part 1 - Dev infrastructure

- `make setup` works on a fresh clone and on a re-run; PostgreSQL replaces SQLite to match production; tests use a separate `testing` database.
- No committed `APP_KEY`; ports bound to `127.0.0.1` on non-standard numbers.
- 17 security advisories closed; Dependabot proposes weekly updates; the PHP 8.5 PDO deprecation is fixed.
- `make check` and CI: Pint, Larastan at max level without a baseline, Deptrac, PHPUnit failing on deprecations; CI adds `composer audit` and a gitleaks secret scan.
- Agent rules in `AGENTS.md`; read-only review agents, skills and hooks for Claude Code in `.claude/`.

## Part 2 - Invoices module

- A framework-free domain, `StatusEnum` renamed `InvoiceStatus` (D1); module-owned migrations (D2); a UUID `Idempotency-Key` on every POST (D3); JSON for everything under `/api` (D4).

## Part 3 - Sending and delivery

- A transactional outbox to Redis with bounded retries (D5); a tolerant delivery listener (D6); shared components in `src/Shared` (D7); a queue worker, a scheduler and Redis with AOF in the stack.

## Part 4 - Lost notifications and the API description

- A job lost in the queue is published again once; one still not handled is reported every hour (D8).
- An OpenAPI description generated from the code, with a local UI to try the API at `/docs/api` (D9).
- Invoices `sending` for more than a day are logged every hour (D10).
- The Domain may use only PHP and `ramsey/uuid`: Deptrac checks the classes, a test checks the function calls.

## Noticed, intentionally not changed

- `config/auth.php` names `'App\Models\User::class'` as a quoted string; there is no User model, so it has no effect.
- The Notifications webhook is an unauthenticated `GET`; the mock stays as is (D6).
