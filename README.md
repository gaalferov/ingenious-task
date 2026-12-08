# Invoices

A Laravel 13 / PHP 8.5 modular monolith for creating invoices and sending them to customers through a notification module.

The Notifications module is a mock integration (a dummy driver and a simulated delivery webhook). The Invoices module creates and shows invoices; sending them comes next. See [`src/Modules/Invoices/README.md`](src/Modules/Invoices/README.md).

## Tech stack

- PHP 8.5, Laravel 13
- PostgreSQL 18, Redis
- Docker (Laravel Sail runtime) and Make
- PHPUnit, Pint, Larastan (PHPStan level max), Deptrac
- GitHub Actions

## Getting started

Requirements: Docker with Compose v2 and `make`. PHP and Composer are not needed on the host.

```bash
make setup
```

`make setup` works on a fresh clone and can be re-run at any time: it creates `.env`, installs dependencies, starts the containers, generates the app key and runs the migrations. `./start.sh` still works and calls it.

The app runs at http://localhost:18080 (health check: `/up`).

Ports are bound to `127.0.0.1` and are deliberately non-standard, so they do not clash with other local stacks. Change them in `.env`.

| Service | Host port | Variable |
|---|---|---|
| App | 18080 | `APP_PORT` |
| PostgreSQL | 15432 | `FORWARD_DB_PORT` |
| Redis | 16379 | `FORWARD_REDIS_PORT` |

Two more containers run on the app image without ports: `queue` (the queue worker) and `scheduler` (`schedule:work`: the outbox relay every five seconds, `outbox:redeliver` hourly and the daily pruning).

## Commands

| Command | Description |
|---|---|
| `make setup` | First run and re-run: `.env`, dependencies, containers, app key, migrations |
| `make up` / `make down` | Start / stop the containers (volumes are kept) |
| `make sh` / `make tinker` / `make psql` | Shell, Tinker or psql in the containers |
| `make logs` | Follow the container logs |
| `make test` | Run the test suite |
| `make test-filter name=...` / `make coverage` | Run matching tests / the suite with a coverage summary |
| `make lint` / `make lint-fix` | Check / fix code style (Pint) |
| `make analyse` | Static analysis (Larastan, PHPStan level max) |
| `make deptrac` | Module boundary check |
| `make audit` | Check dependencies for known security advisories |
| `make check` | Style, static analysis, module boundaries and tests in one go |
| `make openapi` | Write the OpenAPI description to `docs/openapi.json`; browse and try the API at http://localhost:18080/docs/api |
| `make fresh` | Drop all tables, migrate and seed |

`make help` lists every target.

## Quality gates

- **Code style:** Pint with the Laravel preset, plus strict types, final classes and class imports.
- **Static analysis:** Larastan at PHPStan level max, with no baseline.
- **Module boundaries:** Deptrac. A module may use another module only through that module's `Api` namespace.
- **Tests:** PHPUnit on PostgreSQL, in a separate `testing` database, so the development data is never touched.
- **CI:** GitHub Actions runs all of the above plus `composer audit` on pushes to `main` and on pull requests.

## Project structure

Modules live in `src/Modules/<Module>/` and are layered the same way:

| Layer | Contents |
|---|---|
| `Api` | The module's public contract: facade interfaces, data objects, events |
| `Application` | Use cases |
| `Domain` | Entities, value objects and business rules |
| `Infrastructure` | Persistence, external drivers, the module's service provider |
| `Presentation` | HTTP controllers and routes |

Cross-cutting components that are not modules (idempotency, the outbox) live in `src/Shared/<Component>/`, each with its own service provider and migrations; `app/` stays empty (D7).

Tests live in `tests/Unit` and `tests/Feature`.

## More

- [`docs/decisions.md`](docs/decisions.md): architecture decisions with the alternatives that were considered.
- [`IMPROVEMENTS.md`](IMPROVEMENTS.md): changes made to the original setup, and why.
- [`AGENTS.md`](AGENTS.md): rules for AI coding agents working in this repository; [`CLAUDE.md`](CLAUDE.md) and `.claude/` add the Claude Code setup (review agents including a DDD reviewer, skills, hooks).

---

This project is built to the requirements in [`TASK.md`](TASK.md), the original task description, kept unchanged.
