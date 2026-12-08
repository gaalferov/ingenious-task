# Invoices

A Laravel 13 / PHP 8.5 modular monolith that creates, shows and sends invoices, built to [the original task](TASK.md). An Invoices module uses a mock Notifications module only through that module's public `Api`. Sending is built for failure: the status change and the notification job commit in one PostgreSQL transaction (a transactional outbox), a relay, a Redis queue and a worker deliver the email, and the delivery webhook marks the invoice `sent-to-client`.

```mermaid
sequenceDiagram
    actor C as Client
    participant I as Invoices
    participant DB as PostgreSQL
    participant R as Relay
    participant Q as Redis queue
    participant W as Worker
    participant N as Notifications

    C->>I: POST /api/invoices with Idempotency-Key
    I->>DB: insert draft and key, one transaction
    I-->>C: 201 draft
    C->>I: POST /api/invoices/ID/send with a new key
    I->>DB: lock row, draft to sending, outbox row, key
    I-->>C: 202 sending
    loop every 5 seconds
        R->>DB: take unpublished rows, SKIP LOCKED
        R->>Q: push NotifyCustomer
        R->>DB: mark published
    end
    Q->>W: NotifyCustomer
    W->>DB: invoice still sending?
    W->>N: notify the customer, reference is the invoice id
    W->>DB: mark outbox row handled
    Note over C,N: a real provider calls the delivery hook, locally you do
    C->>N: GET /api/notification/hook/delivered/ID
    N->>I: WebhookDeliveredEvent, handled synchronously
    I->>DB: sending to sent-to-client
    N-->>C: 204
    C->>I: GET /api/invoices/ID
    I-->>C: 200 sent-to-client
```

## How it works

1. **Create** - `POST /api/invoices` checks the input (a form request, then value objects in the domain) and stores a `draft`.
2. **Send** - `POST /api/invoices/{id}/send` is one transaction: lock the row, `draft -> sending`, record `NotifyCustomer` in the outbox. `202` at once; `409` if it is not a draft, `422` without product lines.
3. **Relay** - every five seconds `outbox:relay` publishes new rows to the Redis queue.
4. **Notify** - the worker notifies the customer if the invoice is still `sending` (the invoice id is the reference) and marks the row handled.
5. **Deliver** - the provider calls the delivery hook; an Invoices listener moves `sending -> sent-to-client`.

Every `POST` takes a UUID `Idempotency-Key`: a retry with the same key replays the first answer. The API is described in [`docs/openapi.json`](docs/openapi.json); with the stack running, http://localhost:18080/docs/api shows it and lets you try every call.

## How it is built

```mermaid
flowchart TB
    subgraph INV["Invoices module"]
        P["Presentation: HTTP, routes"] --> A["Application: actions, NotifyCustomer job, ports"]
        P --> D["Domain: Invoice aggregate, no framework"]
        A --> D
        IN["Infrastructure: repository, adapters, listener"] --> A
        IN --> D
    end
    subgraph NOT["Notifications module, mock"]
        NINT["internals"] --> NAPI["Api: facade, data, event"]
    end
    subgraph SH["src/Shared"]
        OB["Outbox: relay, redeliver"]
        IK["Idempotency"]
    end
    A -->|records jobs| OB
    IN -->|adapter and listener| NAPI
    P -.->|idempotent route middleware| IK
```

Arrows show what may be used; Deptrac fails `make check` on anything else, and the Domain imports nothing from Laravel. Invoices registers its routes, migrations and bindings in its own provider, so a new module is a new folder, provider and Deptrac layer, and it reuses the outbox and idempotency from `src/Shared`. Laravel built-ins first; custom code only for the domain and the outbox.

## Why it is built this way

Each line links to the full entry in [`docs/decisions.md`](docs/decisions.md), with the alternatives weighed.

- **A framework-free aggregate** ([D1](docs/decisions.md#d1-a-framework-free-invoice-aggregate-with-an-enum-transition-table)): every rule lives in `Invoice`, the transitions in one enum table, all tested without a database. Why not `spatie/laravel-model-states`: see D1.
- **An `Idempotency-Key` stored in the request's transaction** ([D3](docs/decisions.md#d3-a-required-idempotency-key-stored-in-postgresql-in-the-requests-transaction)): the key and the work commit together, so a retry never duplicates.
- **A transactional outbox** ([D5](docs/decisions.md#d5-send-through-a-transactional-outbox-published-to-the-redis-queue)): a broker cannot join a PostgreSQL transaction. Only the email is asynchronous, so `409` and `422` stay immediate.
- **A tolerant, synchronous delivery listener** ([D6](docs/decisions.md#d6-a-tolerant-synchronous-delivery-listener)): a repeat, a draft or another module's id answers `204`; a database error answers `500`, so the provider retries.
- **One redelivery of a lost job** ([D8](docs/decisions.md#d8-the-outbox-redelivers-once-a-job-the-worker-never-handled)): a job not handled 24 hours after publishing is published once more, never twice.
- **Housekeeping** ([D2](docs/decisions.md#d2-the-module-owns-its-schema), [D4](docs/decisions.md#d4-json-for-every-api-response), [D7](docs/decisions.md#d7-cross-cutting-components-live-in-srcshared-not-in-app), [D9](docs/decisions.md#d9-the-api-description-is-generated-from-the-code)): the module owns its migrations, everything under `/api` answers JSON, shared components live in `src/Shared`, and the API description is generated from the code.

## When things go wrong

At least once: a crash loses nothing, and a duplicate email is possible. Every case, with the state it leaves: [failure modes](src/Modules/Invoices/README.md#failure-modes).

| Failure | Outcome |
|---|---|
| Double click or retry | The same key replays the first answer; a second send gets `409` |
| Crash during the send | The status and the outbox row commit together, or neither does |
| Relay, Redis or worker down | The job waits and goes out when they are back |
| Provider down | 8 tries over about 11 hours, then `failed_jobs`, an error log and a manual `queue:retry` |
| Relay or worker crashes mid-way | The job runs again; the reference lets a provider deduplicate |
| Job lost in Redis, or not handled for 24 h | Published once more (at most two emails), then an hourly error log |
| Webhook repeated, for a draft or for another module's id | `204`, nothing changes |

## Known limits

- Delivery is at least once, so a customer can get a second email; an inbox on the consumer side is the next step if the provider cannot deduplicate by the reference.
- Nothing reports a failed job nobody retried within 7 days, or a delivery the provider never confirms; an alert on invoices `sending` for more than a day would (D8).
- The mock delivery hook is an unauthenticated `GET`; a real provider's webhook would be signed (D6).
- There is no authentication, so the idempotency scope is method, path and key (D3).

## Testing strategy

Each rule is tested where it lives, with the cheapest setup that can still fail: domain rules in plain PHPUnit; database guarantees (row locks, `ON CONFLICT`, `SKIP LOCKED`, savepoints) on real PostgreSQL, never mocked; the HTTP contract including the error answers; one end-to-end test through the real Notifications facade. Guard tests were checked by mutation. The table: [tests](src/Modules/Invoices/README.md#tests).

## Where to look

| Evaluation point | Where |
|---|---|
| Architecture and module boundaries | [How it is built](#how-it-is-built), [`deptrac.yaml`](deptrac.yaml), `src/Modules/Invoices` |
| A larger application with more modules | [How it is built](#how-it-is-built), [D2](docs/decisions.md#d2-the-module-owns-its-schema), [D7](docs/decisions.md#d7-cross-cutting-components-live-in-srcshared-not-in-app) |
| Testing strategy | [Testing strategy](#testing-strategy), `tests/` |
| Send and deliver when things go wrong | [When things go wrong](#when-things-go-wrong), [D5](docs/decisions.md#d5-send-through-a-transactional-outbox-published-to-the-redis-queue), [D6](docs/decisions.md#d6-a-tolerant-synchronous-delivery-listener), [D8](docs/decisions.md#d8-the-outbox-redelivers-once-a-job-the-worker-never-handled) |

## How AI was used

Built with Claude Code and the superpowers skills, in one order for every change: brainstorming -> writing-plans -> test-driven-development -> verification-before-completion -> review by three read-only agents (generalist, Spatie conventions, DDD; see [`.claude/agents`](.claude/agents)) -> finishing-a-development-branch. Designs were reviewed as pictures in the brainstorming visual companion before any code.

I am not a DDD expert; I compensate with tooling and review. Every claim here is checked by a test or on the running stack, guard tests were mutation-checked, the API UI was checked in a real browser, and IDE inspections, PHPStan at level max and Deptrac run on every change.

AI did not decide. Every design decision, including the gaps accepted for now, is mine and is recorded in [`docs/decisions.md`](docs/decisions.md). The rules the agents work under: [`AGENTS.md`](AGENTS.md).

## How to try it

Needs Docker, `make`, curl, `jq` and `uuidgen`. The same calls can be made from the browser at http://localhost:18080/docs/api.

```bash
make setup   # app, queue worker, scheduler, PostgreSQL, Redis; migrations
API=http://localhost:18080/api

# 1. Create a draft. Every POST needs a fresh UUID Idempotency-Key.
ID=$(curl -s "$API/invoices" -H "Idempotency-Key: $(uuidgen)" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"customer_name":"Jane Doe","customer_email":"jane@example.com","product_lines":[{"product_name":"Hosting","quantity":2,"unit_price":1500}]}' \
  | jq -r .data.id)

# 2. Send it: 202, "sending".
curl -s -X POST "$API/invoices/$ID/send" -H "Idempotency-Key: $(uuidgen)" -H 'Accept: application/json' | jq .data.status

# 3. Let the relay and the worker run (make logs shows NotifyCustomer ... DONE).
sleep 10

# 4. Confirm delivery, as the provider would: 204.
curl -s -o /dev/null -w '%{http_code}\n' "$API/notification/hook/delivered/$ID"

# 5. View it: "sent-to-client".
curl -s "$API/invoices/$ID" | jq .data.status
```

Calling the hook before the worker has run skips the email (D6).

---

## Technical reference

**Stack:** PHP 8.5, Laravel 13, PostgreSQL 18, Redis, Docker (Laravel Sail runtime) and Make; PHPUnit, Pint, Larastan, Deptrac, Scramble; GitHub Actions.

### Setup and ports

Requirements: Docker with Compose v2 and `make`; PHP and Composer are not needed on the host. `make setup` works on a fresh clone and can be re-run: it creates `.env`, installs dependencies, starts the containers, generates the app key and runs the migrations (`./start.sh` calls it). The app runs at http://localhost:18080 (health check: `/up`).

Ports are bound to `127.0.0.1` and deliberately non-standard; change them in `.env`.

| Service | Host port | Variable |
|---|---|---|
| App | 18080 | `APP_PORT` |
| PostgreSQL | 15432 | `FORWARD_DB_PORT` |
| Redis | 16379 | `FORWARD_REDIS_PORT` |

Two more containers run on the app image without ports: `queue` (the worker) and `scheduler` (the relay every five seconds, `outbox:redeliver` hourly, the daily pruning).

### Commands

| Command | Description |
|---|---|
| `make setup` | First run and re-run: `.env`, dependencies, containers, app key, migrations |
| `make up` / `make down` | Start / stop the containers (volumes are kept) |
| `make test` / `make test-filter name=...` | The test suite / matching tests only |
| `make check` | Style, static analysis, module boundaries and tests in one go |
| `make openapi` | Write the API description to `docs/openapi.json` |
| `make logs` / `make sh` / `make psql` | Container logs, a shell, psql |

`make help` lists every target.

### Quality gates

- **Code style:** Pint with the Laravel preset, plus strict types, final classes and class imports.
- **Static analysis:** Larastan at PHPStan level max, with no baseline.
- **Module boundaries:** Deptrac, per module and per layer.
- **Tests:** PHPUnit on PostgreSQL, in a separate `testing` database.
- **CI:** GitHub Actions runs all of the above plus `composer audit` and a gitleaks secret scan.

### Project structure

| Path | Contents |
|---|---|
| `src/Modules/<Module>/` | `Api` (public contract), `Application` (actions, jobs, ports), `Domain`, `Infrastructure` (persistence, adapters, provider), `Presentation` (HTTP) |
| `src/Shared/<Component>/` | Idempotency and the outbox, each with its own provider and migrations; `app/` stays empty |
| `tests/Unit`, `tests/Feature` | Domain tests without a database; everything else on PostgreSQL |

Key files: [`Invoice.php`](src/Modules/Invoices/Domain/Invoice.php), [`InvoiceStatus.php`](src/Modules/Invoices/Domain/Enums/InvoiceStatus.php), [`SendInvoiceAction.php`](src/Modules/Invoices/Application/Actions/SendInvoiceAction.php), [`NotifyCustomer.php`](src/Modules/Invoices/Application/Jobs/NotifyCustomer.php), [`src/Shared/Outbox`](src/Shared/Outbox), [`MarkInvoiceDeliveredListener.php`](src/Modules/Invoices/Infrastructure/Listeners/MarkInvoiceDeliveredListener.php), [`SendAndDeliverTest.php`](tests/Feature/Invoices/SendAndDeliverTest.php).

### Further reading

- [`src/Modules/Invoices/README.md`](src/Modules/Invoices/README.md): the module's design, failure modes and tests.
- [`docs/decisions.md`](docs/decisions.md): architecture decisions with the alternatives weighed.
- [`IMPROVEMENTS.md`](IMPROVEMENTS.md): changes made to the original setup, and why.
- [`AGENTS.md`](AGENTS.md): rules for AI coding agents; [`CLAUDE.md`](CLAUDE.md) and `.claude/` add the Claude Code setup.
