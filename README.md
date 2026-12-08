# Invoices

A Laravel 13 / PHP 8.5 modular monolith that creates, shows and sends invoices, built to [the original task](TASK.md). The Invoices module talks to a mock Notifications module only through that module's public `Api`, and [Deptrac](deptrac.yaml) checks that boundary, plus the layers inside Invoices, on every `make check` and in CI. Sending is the hard part. The status change and the notification job commit in one PostgreSQL transaction (a transactional outbox), then a relay, a Redis queue and a worker deliver the email, and the delivery webhook marks the invoice `sent-to-client`.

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

## Run it

```bash
make setup   # app, queue worker, scheduler, PostgreSQL, Redis; migrations
make check   # code style, static analysis, Deptrac and the tests
```

Then open http://localhost:18080/docs/api to read the API and send requests from the browser, or follow [How to try it](#how-to-try-it) with curl. Docker and `make` are all the host needs.

## How it works

```mermaid
stateDiagram-v2
    direction LR
    state "sent-to-client" as SentToClient
    [*] --> draft : create
    draft --> sending : send, needs a product line
    sending --> SentToClient : delivery confirmed
    SentToClient --> [*]
```

| Method | Endpoint | Answer |
|---|---|---|
| `POST` | `/api/invoices` | `201` with the draft and a `Location` header; `422` for invalid input |
| `GET` | `/api/invoices/{id}` | `200` with the invoice, lines and totals; `404` |
| `POST` | `/api/invoices/{id}/send` | `202`, the invoice is `sending`; `409` if it is not a draft; `422` without product lines |
| `GET` | `/api/notification/hook/delivered/{id}` | `204`; the mock provider's delivery webhook |


1. `POST /api/invoices` checks the input (a form request, then value objects in the domain) and stores a `draft`.
2. `POST /api/invoices/{id}/send` runs one transaction: it locks the row, moves the invoice to `sending` and records `NotifyCustomer` in the outbox. The answer is `202` right away, `409` if the invoice is not a draft, `422` if it has no product lines.
3. Every five seconds `outbox:relay` publishes new outbox rows to the Redis queue.
4. The worker notifies the customer if the invoice is still `sending`, with the invoice id as the reference, and marks the outbox row handled.
5. The provider calls the delivery hook, and an Invoices listener moves the invoice to `sent-to-client`.

Every `POST` needs a UUID `Idempotency-Key` (`400` without one); a retry with the same key gets the first answer again. The API description is in [`docs/openapi.json`](docs/openapi.json). With the stack running, open http://localhost:18080/docs/api to read it and send requests from the browser.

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

The arrows are the only dependencies [Deptrac](deptrac.yaml) allows. Anything else fails `make check` and CI: Invoices reaching into Notifications internals, say, or the Domain using any library but `ramsey/uuid`. A test adds what Deptrac can't see, calls to Laravel helpers such as `now()` from the Domain. A module registers its routes, migrations and bindings in its own provider, so a new module is a folder, a provider listed in `bootstrap/providers.php` and its layers in `deptrac.yaml`, and it can reuse the outbox and the idempotency middleware from `src/Shared`. I used Laravel's own tools wherever they fit and wrote custom code only for the domain and the outbox.

## Why it is built this way

The full reasoning, with the alternatives, is in [`docs/decisions.md`](docs/decisions.md).

- The `Invoice` aggregate is plain PHP. The rules live in it and the status transitions in one enum table, so the domain tests need no database ([D1](docs/decisions.md#d1-a-framework-free-invoice-aggregate-with-an-enum-transition-table)). [D1](docs/decisions.md#d1-a-framework-free-invoice-aggregate-with-an-enum-transition-table) also explains why `spatie/laravel-model-states` doesn't fit here.
- The `Idempotency-Key` is stored in the same transaction as the work, so a retry can't create a second invoice or send twice ([D3](docs/decisions.md#d3-a-required-idempotency-key-stored-in-postgresql-in-the-requests-transaction)).
- A broker can't join a PostgreSQL transaction, hence the outbox ([D5](docs/decisions.md#d5-send-through-a-transactional-outbox-published-to-the-redis-queue)). Only the email is asynchronous; `409` and `422` still come back immediately.
- The delivery listener runs synchronously and answers `204` to repeats, drafts and other modules' ids. A database error gives `500`, so the provider retries ([D6](docs/decisions.md#d6-a-tolerant-synchronous-delivery-listener)).
- A job the worker hasn't handled 24 hours after publishing is published once more, never twice ([D8](docs/decisions.md#d8-the-outbox-redelivers-once-a-job-the-worker-never-handled)).
- An invoice that stays `sending` for more than a day is logged every hour, so support can find a failed job nobody retried or a delivery nobody confirmed ([D10](docs/decisions.md#d10-an-hourly-report-of-invoices-stuck-in-sending)).
- Smaller ones: the module owns its migrations ([D2](docs/decisions.md#d2-the-module-owns-its-schema)), everything under `/api` answers JSON ([D4](docs/decisions.md#d4-json-for-every-api-response)), shared components live in `src/Shared` ([D7](docs/decisions.md#d7-cross-cutting-components-live-in-srcshared-not-in-app)), and the API description is generated from the code ([D9](docs/decisions.md#d9-the-api-description-is-generated-from-the-code)).

## Scope

Three endpoints don't strictly need an outbox, a redelivery and a generated API description. I built them because the task asks how the workflow recovers and how it would grow, and both answers are easier to show in code than to argue. For a one-day version I'd keep the domain, the idempotency key and the outbox, and drop the redelivery ([D8](docs/decisions.md#d8-the-outbox-redelivers-once-a-job-the-worker-never-handled)), the stuck report ([D10](docs/decisions.md#d10-an-hourly-report-of-invoices-stuck-in-sending)) and the API description ([D9](docs/decisions.md#d9-the-api-description-is-generated-from-the-code)).

## When things go wrong

Delivery is at least once: a crash loses nothing, but the customer can get a duplicate email. Every case, with the state it leaves, is in the module's [failure modes](src/Modules/Invoices/README.md#failure-modes).

| Failure | Outcome |
|---|---|
| Double click or retry | The same key replays the first answer; a second send gets `409` |
| Crash during the send | The status and the outbox row commit together, or neither does |
| Relay, Redis or worker down | The job waits and goes out when they are back |
| Provider down | 8 tries over about 11.4 hours, then `failed_jobs`, an error log and a manual `queue:retry` |
| Relay or worker crashes mid-way | The job runs again; the reference lets a provider deduplicate |
| Job lost in Redis, or not handled for 24 h | Published once more (at most two emails), then an hourly error log |
| Webhook repeated, for a draft or for another module's id | `204`, nothing changes |

An invoice still `sending` after a day, because its failed job was never retried or the provider never confirmed delivery, shows up in an error log every hour ([D10](docs/decisions.md#d10-an-hourly-report-of-invoices-stuck-in-sending)).

## Testing strategy

Each rule is tested at the level where it lives. Domain rules run as plain PHPUnit. Database behaviour runs on real PostgreSQL, because a mock would only test the mock: the row lock against a second session, savepoints, `ON CONFLICT` and the outbox queries. HTTP tests cover every answer in the API table, and one end-to-end test goes through the real Notifications facade. Tests that passed before their code existed were checked by mutation by hand: I broke the code on purpose and made sure they failed. The full table: [tests](src/Modules/Invoices/README.md#tests).

## Where to look

| Evaluation point | Where |
|---|---|
| Architecture and module boundaries | [How it is built](#how-it-is-built), [`deptrac.yaml`](deptrac.yaml), `src/Modules/Invoices` |
| A larger application with more modules | [How it is built](#how-it-is-built), [D2](docs/decisions.md#d2-the-module-owns-its-schema), [D7](docs/decisions.md#d7-cross-cutting-components-live-in-srcshared-not-in-app) |
| Testing strategy | [Testing strategy](#testing-strategy), `tests/` |
| Send and deliver when things go wrong | [When things go wrong](#when-things-go-wrong), [D5](docs/decisions.md#d5-send-through-a-transactional-outbox-published-to-the-redis-queue), [D6](docs/decisions.md#d6-a-tolerant-synchronous-delivery-listener), [D8](docs/decisions.md#d8-the-outbox-redelivers-once-a-job-the-worker-never-handled), [D10](docs/decisions.md#d10-an-hourly-report-of-invoices-stuck-in-sending) |

## How AI was used

I built this with Claude Code and the superpowers skills. Every change went the same way: brainstorming, writing-plans, test-driven-development, verification-before-completion, a review by three read-only agents (generalist, Spatie conventions, DDD; see [`.claude/agents`](.claude/agents)), then finishing-a-development-branch. I looked at each design as a picture in the brainstorming visual companion before any code was written.

I'm not a DDD expert, so I lean on tooling and review. The review agents earned their place: on the last branch they found that pruning could delete a notification still waiting to be published again. Claims in these docs are backed by a test or by a check on the running stack, and the API page was clicked through in a real browser.

AI didn't make the decisions. Every design choice, including the gaps I accepted, is mine and is written down in [`docs/decisions.md`](docs/decisions.md). The rules the agents follow are in [`AGENTS.md`](AGENTS.md).

## How to try it

You need Docker, `make`, curl, `jq` and `uuidgen`. The same calls work from http://localhost:18080/docs/api.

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

Calling the hook before the worker has run skips the email ([D6](docs/decisions.md#d6-a-tolerant-synchronous-delivery-listener)).

## Technical reference

Stack: PHP 8.5, Laravel 13, PostgreSQL 18, Redis, Docker (Laravel Sail runtime) and Make; PHPUnit, Pint, Larastan, Deptrac, Scramble; GitHub Actions.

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

- Pint with the Laravel preset, plus strict types, final classes and imported class names.
- Larastan at PHPStan level max, no baseline.
- Deptrac, per module and per layer.
- PHPUnit on PostgreSQL, in a separate `testing` database.
- GitHub Actions runs all of these, plus `composer audit` and a gitleaks secret scan.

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
