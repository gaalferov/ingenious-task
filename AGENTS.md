# AGENTS.md

Guidance for AI coding agents (Claude Code, Codex, Cursor and others) in this repository.

## What this is

A Laravel 13 / PHP 8.5 modular monolith with an Invoices module next to a Notifications module. Requirements for the Invoices module are in `TASK.md`; infrastructure changes are summarised in `IMPROVEMENTS.md`.

## Commands

Everything runs in Docker through `make`; PHP and Composer are not installed on the host. Never run `php`, `composer` or `vendor/bin/*` on the host.

| Command | What it does |
|---|---|
| `make setup` | First run and re-run: `.env`, dependencies, containers, app key, migrations |
| `make up` / `make down` | Start / stop the containers (volumes are kept) |
| `make sh` / `make tinker` / `make psql` / `make logs` | Shell, Tinker, psql, container logs |
| `make test` | PHPUnit (`php artisan test`) |
| `make test-filter name=...` / `make coverage` | Matching tests only / suite with coverage (pcov) |
| `make lint` / `make lint-fix` | Pint check / fix |
| `make analyse` | Larastan, PHPStan level max, no baseline |
| `make deptrac` | Module boundary check |
| `make check` | lint + analyse + deptrac + test; run before calling work done |
| `make artisan CMD="..."`, `make composer CMD="..."` | Any artisan / composer command |

## Architecture

- Modules live in `src/Modules/<Module>/` (namespace `Modules\<Module>\`), layered as `Api`, `Application`, `Domain`, `Infrastructure`, `Presentation`.
- A module uses another module only through that module's `Api` namespace (facade interfaces, data objects, events). `deptrac.yaml` enforces this; `make deptrac` fails otherwise.
- Each module registers its bindings through its own service provider (listed in `bootstrap/providers.php`). The Notifications routes file is required from `routes/api.php`; Invoices loads its routes and migrations (`src/Modules/Invoices/Infrastructure/Database/Migrations`) from its provider, which is not deferred, and maps its domain exceptions to HTTP there.
- Invoices layers are enforced by Deptrac: the Domain depends on nothing from `Illuminate\*`; Application uses the Domain; Infrastructure and Presentation use both. Only Infrastructure (adapters) may use another module's `Api`; Application declares the port it needs.
- Everything under `/api` answers JSON. Every POST under `/api` requires a UUID `Idempotency-Key` (route middleware `idempotent`, attached per route); such a request runs in one database transaction, so it must not call the network. Follow-up work is recorded with `Shared\Outbox\Outbox::add()` inside the use case's own transaction, so it commits with the data; `outbox:relay` publishes it to the Redis queue, and `outbox:redeliver` publishes it again once if the worker never handled it. Never dispatch a job directly inside such a transaction.
- The Docker stack runs a `queue` worker and a `scheduler` (`schedule:work`) next to the app. A running worker keeps the old code: after changing a job, run `make artisan CMD="queue:restart"`.
- Cross-cutting components (`Shared\Idempotency`, `Shared\Outbox`) live in `src/Shared/<Component>/` with their code, migrations and own service provider; `app/` stays empty. Only `Invoices_Application` may use `Shared_Outbox` (Deptrac).
- Architecture decisions go to `docs/decisions.md` as a new numbered entry (one log, not a file per decision).
- `src/Modules/Notifications` is a mock integration (dummy driver, simulated delivery webhook). Do not change it; adapt to it from the Invoices side.
- Database: PostgreSQL. Money is stored and calculated as integers. Ids: UUID v7 for domain entities and anything that leaves the database (API, notification reference); technical tables (`idempotency_keys`, `outbox_messages`, Laravel's `failed_jobs`) keep Laravel's bigint `id()`.

## Code rules

- Application code (`app`, `src`, `database`, `tests`): `declare(strict_types=1);`, `final` classes, imports via `use` (no inline fully-qualified class names). Pint (`pint.json`) enforces this.
- Framework files in `bootstrap`, `config`, `public`, `routes` and `artisan` stay as Laravel ships them and are excluded from Pint.
- PHPStan runs at level max with no baseline. Fix the error; a `@phpstan-ignore <identifier>` is only for a genuine framework limitation and needs a reason comment (see the `phpstan-burndown` skill).
- English in code, comments and docs; hyphen-minus `-` only, never en or em dashes.

## Tests

- PHPUnit, `tests/Unit` and `tests/Feature`, test method names in camelCase (`testDeliveredHookDispatchesEvent`), like the existing tests.
- Tests run against the PostgreSQL `testing` database (`phpunit.xml` forces it), never the development database.

## Commits

- Conventional Commits: `<type>(<scope>): <imperative summary>`, types `feat`, `fix`, `refactor`, `test`, `docs`, `build`, `ci`, `style`, `chore`; the scope (`invoices`, `notifications`) is optional.
- One logical change per commit, each green on `make check`. A mechanical change (lock file, mass formatting) and a large change to code that came with the original repository get their own commits; a small adjustment of such code (a rename, a moved file) rides along with the work that needs it.
- A body only when the reason is not obvious from the summary (send order, idempotency, locking).
- Fix unpushed work by folding the fix into the commit it corrects, not with a follow-up "fix" commit.
- Commits carry the author's identity only, no co-author trailers for tools. `main` is protected: changes reach it through pull requests with green checks.

## Safety

- Never read or print `.env`; use `.env.example` for the variable names. Never run `docker compose config` without `--quiet`.
- `IMPROVEMENTS.md` stays short: a few one-line bullets per part, no per-change entries.
