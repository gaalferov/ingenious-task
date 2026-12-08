# Decisions

Architecture decisions of this repository, oldest first. Each entry gives the context, the decision, the alternatives that were considered and the consequences. A decision is not rewritten later: a new entry supersedes it and says so. Factual corrections (a wrong path, an overstated claim) are made in place.

- [D1](#d1-a-framework-free-invoice-aggregate-with-an-enum-transition-table) A plain PHP `Invoice` aggregate; the status rules live in `InvoiceStatus`; no framework in the Domain.
- [D2](#d2-the-module-owns-its-schema) The Invoices module owns its migrations; one database.
- [D3](#d3-a-required-idempotency-key-stored-in-postgresql-in-the-requests-transaction) Every POST needs a UUID `Idempotency-Key`, stored in the request's transaction.
- [D4](#d4-json-for-every-api-response) Every `/api` response is JSON; domain errors answer 404, 409 or 422.
- [D5](#d5-send-through-a-transactional-outbox-published-to-the-redis-queue) Sending records the job in an outbox; a relay publishes it to Redis (supersedes parts of D1 and D3).
- [D6](#d6-a-tolerant-synchronous-delivery-listener) A synchronous delivery listener; repeats, drafts and other modules' ids change nothing.
- [D7](#d7-cross-cutting-components-live-in-srcshared-not-in-app) Cross-cutting code lives in `src/Shared/<Component>`; `app/` stays empty.
- [D8](#d8-the-outbox-redelivers-once-a-job-the-worker-never-handled) The outbox publishes again, once, a job the worker never handled.
- [D9](#d9-the-api-description-is-generated-from-the-code) The OpenAPI description is generated from the code; what the code cannot tell lives in `ApiDocs` classes.
- [D10](#d10-an-hourly-report-of-invoices-stuck-in-sending) Invoices `sending` for more than a day are logged every hour.

## D1. A framework-free `Invoice` aggregate with an enum transition table

**Context.** `TASK.md` states invariants: an invoice is created only as `draft`, is sent only from `draft`, becomes `sent-to-client` only from `sending`, needs product lines with positive quantity and unit price to be sent, and derives its totals. Domain-Driven Design is preferred, and the module has to stay clear when more modules join.

**Decision.** `Invoice` is a plain PHP aggregate root. Product lines are value objects inside it; id, name, email, quantity, unit price and money are self-validating value objects, and `Customer` groups a name and an email. One `Name` value object holds the rule for both the customer name and the product name (1 to 255 characters, no control characters, not blank); if the two ever need different rules, it splits into two. The status graph lives in one place, `InvoiceStatus::canTransitionTo()`. Eloquent models are persistence records in Infrastructure, mapped to and from the aggregate by the repository. Deptrac forbids `Illuminate\*` in the Domain.

**Alternatives.**
- `spatie/laravel-model-states` on an Eloquent model. A good choice where the Eloquent model is the aggregate (the style of Spatie's "Laravel Beyond CRUD"): state classes and transition configuration come for free. It does not fit a framework-free domain: the state lives on the model through a cast; `transitionTo()` assigns the new state and calls `save()` itself, which fights a conditional update owned by the repository (the send step needs one); the package docs warn against a hyphen in a state name, while the task's status is `sent-to-client`; and it adds a runtime dependency. Three states and two transitions do not pay for it. If the states gain their own behaviour later, the State pattern can move into the Domain as plain classes.
- An Eloquent model as the aggregate with enum guards. The least code, but the rules can be bypassed through `update()` or the `lines()` relation, and every test of a rule needs the framework and a database.

**Consequences.** More code than Active Record: the repository maps records to the aggregate. The domain tests are plain PHPUnit without the application or a database. The send step can put its compare-and-set into the repository (superseded by D5: a row lock took its place).

Sources: [laravel-model-states introduction](https://spatie.be/docs/laravel-model-states/v2/introduction), [serializing states](https://github.com/spatie/laravel-model-states/blob/main/docs/working-with-states/02-serializing-states.md), [Laravel Beyond CRUD](https://spatie.be/index.php/courses/laravel-beyond-crud/intro).

## D2. The module owns its schema

**Context.** In a modular monolith a module should own its tables and be removable without leaving schema behind.

**Decision.** The Invoices migrations live in `src/Modules/Invoices/Infrastructure/Database/Migrations` and are loaded by the module's service provider with `loadMigrationsFrom()`. The original migrations were moved unchanged: Laravel records only the file name, so nothing runs twice; schema changes go into new migrations. One database, schema `public`, tables prefixed with the module name, foreign keys only inside the module, and no other module reads these tables. The provider is not deferred, otherwise it would never load the migrations and routes.

**Alternatives.**
- Keep `database/migrations` (the Laravel default): simpler, but nothing shows which module a table belongs to.
- A PostgreSQL schema per module: stronger isolation, but `migrate:fresh` and `RefreshDatabase` drop tables only in the `search_path` schemas, so it needs configuration for no gain with two tables.
- CHECK constraints for positive quantity and price: defence in depth, but Blueprint has no API for them (raw SQL) and the aggregate is the only writer.

**Consequences.** Larastan reads migrations from every folder that has them (`databaseMigrationsPath`). The two options above stay open if more writers or modules appear.

## D3. A required `Idempotency-Key`, stored in PostgreSQL in the request's transaction

**Context.** A double click or a client retry after a timeout must not create a second invoice, and later must not send a second email. Laravel has no built-in idempotency.

**Decision.** Every POST under `/api` requires an `Idempotency-Key` header with a UUID (otherwise 400), following the IETF draft "The Idempotency-Key HTTP Header Field". The draft leaves the key's format to the server and recommends a UUID. Requiring one rules out trivial keys such as `1` that two clients would both pick, which matters while all clients share one key space (there is no authentication); it does not prove that a key is random. The key is accepted bare or quoted (the draft's examples quote it) and compared in lower case. The `idempotent` route middleware inserts the key with `insertOrIgnore` (PostgreSQL `ON CONFLICT DO NOTHING`) in the same transaction as the request's work and stores the 2xx response in that row before the commit.
- A repeat with the same key gets the stored response with `Idempotent-Replayed: true`.
- The same key with a different request (method, URI with its query string, or body) gets 422.
- A non-2xx response rolls the transaction back and frees the key.
- A parallel duplicate waits on the unique index until the first request commits, then replays it (checked with two PostgreSQL sessions: the second insert waited for the commit and inserted nothing).
- Keys live 24 hours (`MassPrunable`, `model:prune` scheduled daily).

**Alternatives.**
- Redis with `Cache::lock` and a cached response: less code, but the key and the work do not commit together. A crash after the commit lets a retry create a duplicate, and a Redis restart loses the keys.
- Any string up to 255 characters, as Stripe accepts: allows ULIDs and keys derived from business data, but trivial keys from different clients collide in the shared key space.
- An optional header: keyless clients stay unprotected, and there are two code paths.
- A third-party package: a new runtime dependency for about a hundred lines.

**Consequences.**
- A request behind the middleware runs in one database transaction, so it must not call the network. The send use case owns its own transaction: the atomic `draft -> sending` and a notification job dispatched to the `database` queue connection, so the job row commits with the status (a transactional outbox from stock Laravel); it answers 202. Behind the middleware that transaction nests as a savepoint, and the middleware adds only the key row. A job dispatched to redis or sync inside it would escape a rollback, so those connections are not used there. (Superseded by D5: the job is recorded in an outbox table and published to Redis after the commit.)
- A stored response keeps a copy of the customer's name and email for 24 hours.
- The scope is method, path and key, because the project has no authentication. With authentication the user id must join the scope and the unique index; otherwise a client that knows another client's key and request body could read that response.
- The local Docker stack runs no scheduler; production runs `schedule:run` from cron. (Superseded by D5: the stack runs a scheduler.)

Sources: [the IETF draft](https://datatracker.ietf.org/doc/draft-ietf-httpapi-idempotency-key-header/), [Stripe idempotent requests](https://docs.stripe.com/api/idempotent_requests).

## D4. JSON for every `/api` response

**Context.** Laravel renders errors as JSON only for `Accept: application/json` or XHR requests. A plain curl got a 302 redirect on a validation error and an HTML 404 for a malformed id.

**Decision.** `shouldRenderJsonWhen()` in `bootstrap/app.php` renders everything under `api/*` as JSON. The Invoices module maps its own domain exceptions in its provider (invalid data 422, unknown invoice 404, a forbidden status change 409, sending without lines 422) and does not report them to the log, because they are client errors; the Domain knows nothing about HTTP.

**Alternatives.** Documenting "send an `Accept` header"; a middleware in the module that forces the header (custom code for a framework feature).

**Consequences.** One application-wide rule in the global bootstrap; the Notifications 404 for an unknown action is JSON too. The create request validates only the JSON body (`validationData()`), so query string and form fields are ignored, and the Idempotency-Key fingerprint covers everything that is read.

## D5. Send through a transactional outbox, published to the Redis queue

**Context.** Sending notifies the customer through the Notifications module and moves the invoice to `sending`. The two writes go to different systems: a crash between them loses the email, or sends one for an invoice that never left `draft`. D3 keeps the network out of request transactions, and a broker (Redis now; RabbitMQ, Kafka or SQS later) cannot join a PostgreSQL transaction.

**Decision.** `SendInvoiceAction` runs one transaction that touches PostgreSQL only: it loads the invoice with a row lock (`lockForUpdate()`), calls `send()`, saves the status and records the `NotifyCustomer` job in `outbox_messages` (`Shared\Outbox\Outbox::add()`); the endpoint answers 202. `outbox:relay`, scheduled every five seconds, publishes unpublished rows oldest first, one per transaction (`FOR UPDATE SKIP LOCKED`, dispatch, mark `published_at`), to the queue on Redis. The worker runs `NotifyCustomer` on the `invoices` queue.
- Retries are Laravel job attributes: 8 tries over about 11.4 hours (backoff from 1 minute to 5 hours), a 30-second timeout. After the last try the job is in `failed_jobs` (the dead-letter queue) and `failed()` logs an error with the invoice id; it is re-run by hand with `queue:retry --queue=invoices` once the cause is fixed.
- The job carries only the invoice id, reads the invoice when it runs and does nothing unless it is still `sending`.
- The row lock makes a concurrent send wait and then get 409. Checked on the local stack: four parallel sends with different keys gave one 202, three 409 and one outbox row.
- Redis runs with AOF (`appendonly yes`), so a restart loses at most about a second of published jobs.
- The payload is the serialized job encrypted with the app key (Laravel's `Encrypter`, authenticated): the relay unserializes only what this application wrote, so a row changed in the database cannot smuggle in an object, and it allows only the job's own class.
- The relay runs every five seconds with `withoutOverlapping(1)`: a run is skipped while the previous one is still going, and the lock expires after a minute instead of the default day, so a run killed mid-way (a container stop) stalls the relay for a minute at most. Relays on several servers do not publish a row twice thanks to `SKIP LOCKED`; `onOneServer()` is not used because its lock is per minute, not per run.
- The local stack runs a `queue` worker and a `scheduler` (relay and pruning). This supersedes two sentences of D3 (follow-up work is recorded in the outbox, not dispatched to the `database` queue; the local stack now runs a scheduler) and D1's mentions of a compare-and-set in the repository: the row lock took its place.

**Alternatives.**
- Queuing the whole send command (asynchronous request-reply: 202 with a `Location` to an operation the client polls): it fits long-running work or absorbing load spikes. Here the command is a database transaction of a few milliseconds, so queuing it would only take away the immediate 409 and 422 answers and add an operation resource to store and poll. Only the slow, unreliable part, the email, is asynchronous. The 202 therefore embeds the invoice in `sending` and carries no `Location`: the client already knows the invoice, and `GET /api/invoices/{invoiceId}` shows when it reaches `sent-to-client`.
- The job row on the `database` queue in the same transaction: atomic with no custom code, but the guarantee holds only while the queue lives in the same database; moving the queue to Redis or a broker would quietly turn it into a dual write.
- `dispatch()->afterCommit()` to Redis: no network inside the transaction, but a crash between the commit and the push loses the notification.
- Calling the facade inside the request: holds the transaction over the network, and a failure in between leaves the email and the status out of step.
- An hourly scheduled `queue:retry`: a job that keeps failing would be retried forever (each retry resets the attempts and writes a new `failed_jobs` row), so bounded backoff and a manual retry replace it.
- A compare-and-set `UPDATE ... WHERE status = 'draft'` instead of the row lock: the same guarantee, but the aggregate would have to carry its previous status.

**Consequences.**
- At least once, never lost: a relay that crashes after the push and before the mark publishes the job again, and a worker that dies after the provider accepted the email sends it again. The notification's reference is the invoice id, so a provider can deduplicate; an inbox table is the next step if it cannot.
- One more process to watch: unpublished rows older than a few seconds mean the relay is down. A notification leaves at most about five seconds after the commit. Rotating the app key keeps the old key in `APP_PREVIOUS_KEYS` until no outbox row is unpublished or waiting for its redelivery (D8). A row that cannot be unserialized stops the relay at that row (reported on every run) until it is fixed by hand.
- A job lost after publishing (Redis lost data) is published again once by `outbox:redeliver` (D8). A failed job pruned from `failed_jobs` after 7 days without a manual retry leaves its invoice `sending`.
- `outbox_messages` and `failed_jobs` are application tables shared by modules, like `idempotency_keys`: `outbox_messages` lives in `src/Shared/Outbox` (D7), `failed_jobs` in `database/migrations`. Handled outbox rows (D8) and failed jobs are pruned after 7 days.

Sources: [transactional outbox](https://microservices.io/patterns/data/transactional-outbox.html), [Laravel queues: jobs and database transactions, failed jobs](https://laravel.com/docs/13.x/queues).

## D6. A tolerant, synchronous delivery listener

**Context.** The Notifications module dispatches `WebhookDeliveredEvent` from `GET /api/notification/hook/delivered/{reference}` inside that request. Providers repeat webhooks, other modules can send notifications through the same module with their own ids, and the mock hook has no authentication, so anyone who knows an invoice id can call it. The Notifications module is not changed.

**Decision.** `MarkInvoiceDeliveredListener`, a listener in the Invoices Infrastructure layer (it adapts another module's event), is registered in the module's provider and calls the `MarkInvoiceSentToClientAction` use case. The action locks the invoice row and:
- moves `sending -> sent-to-client`;
- does nothing for an invoice that is `sent-to-client` already (a repeat);
- logs a warning and does nothing for a `draft` (never sent);
- throws `InvoiceNotFound` for an unknown id, which the listener catches and logs at debug level: the id belongs to another module's notification.

The webhook answers 204 in all these cases. A database error propagates, the webhook answers 500 and a real provider retries it. The listener runs synchronously: the work is one short database transaction.

**Alternatives.**
- A queued listener: the webhook answers at once, but delivery then depends on the worker too, and a failure is no longer visible to the provider.
- Answering an error for a draft or an unknown id: a real provider would retry it for days.

**Consequences.**
- Through the unauthenticated mock hook anyone can mark a `sending` invoice delivered. A real provider integration verifies the webhook's signature before the event is dispatched; the listener only ever moves an invoice along the allowed transition.
- A delivery report that arrives before the job has run (forged, or the mock hook called by hand too early) wins: the invoice becomes `sent-to-client`, the job then skips it and no email goes out. A real provider reports delivery only after sending, and its signed webhook closes the forged case.

## D7. Cross-cutting components live in `src/Shared`, not in `app/`

**Context.** The original repository keeps `app/` empty (`app/.gitkeep`) and puts all code in `src/Modules`. Idempotency (Part 2) and the outbox (Part 3) are not modules: they have no domain and serve any module. They were first placed in Laravel's technical folders (`app/Http/Middleware`, `app/Models`, `app/Console/Commands`, `app/Outbox`, `database/migrations`), which scattered each component and hid what belongs together.

**Decision.** Each cross-cutting component is one folder in `src/Shared/<Component>` (namespace `Shared\`, a PSR-4 entry in `composer.json`) with its code, its migrations and its own service provider:
- `Shared\Idempotency`: the `EnsureIdempotency` middleware, the `IdempotencyKey` model, the migration; its provider registers the `idempotent` alias, the migrations and the daily pruning.
- `Shared\Outbox`: the `Outbox` service, the `OutboxMessage` model, the `outbox:relay` and `outbox:redeliver` commands (D8), the listener that marks a job handled, the migrations; its provider registers the commands, the listener, the migrations and the schedule.

`app/` stays empty. `bootstrap/app.php` keeps only the application-wide JSON rule for `/api` (D4); `routes/console.php` keeps only the pruning of Laravel's own `failed_jobs`. Deptrac gives each component a layer: it may use the framework only, and only `Invoices_Application` may use `Shared_Outbox`. The migrations moved with their file names, so nothing runs twice (as in D2).

**Alternatives.**
- Keep them in `app/`: no autoload change, but against the original layout, and a component's parts sit in four folders.
- The outbox inside the Invoices module with a module-owned table: the module would own all of it (D2), but the next module that sends something would copy the outbox and the relay; idempotency would still need a shared home.

**Consequences.** A component reads like a small package and can move to its own package later. Modules depend on `Shared` explicitly, through Deptrac rules, never the other way round.

## D8. The outbox redelivers, once, a job the worker never handled

**Context.** After D5 the outbox knows that a job was published, not that it ran. A job lost in Redis after publishing leaves its invoice `sending` unnoticed. Two other cases leave an invoice `sending` with nothing reporting it, accepted for now: a failed job nobody retried within the 7 days `failed_jobs` keeps it, and a delivery the provider never confirms. An alert on invoices `sending` for longer than a day would close both; it belongs to the Invoices module (D10 adds it).

**Decision.**
- `outbox_messages` gets `handled_at`, set when the worker is done with the job: it succeeded (`JobProcessed`) or failed for good (`JobFailed`, the job is in `failed_jobs`). It gets `redeliveries` too, a counter.
- The relay dispatches inside `Context::scope()` with the row id as hidden context; Laravel carries the context in the queue payload and restores it before the job runs, and `queue:retry` keeps it. Job classes do not change.
- `MarkOutboxMessageHandledListener` marks the row on both events, only for the row's own job class and not for a job that released itself. It never throws (on `JobFailed` it runs before the worker writes `failed_jobs`) and updates in a savepoint, because on PostgreSQL a failed statement aborts the surrounding transaction.
- `outbox:redeliver`, hourly, resets `published_at` of rows published more than 24 hours ago (`--after`), never handled and not yet redelivered, and increments `redeliveries`; the relay publishes them on its next run. One warning per row. A row still not handled after its redelivery is reported as one error per run with the ids, until it is handled or pruned, and is not sent again.
- The threshold must exceed the longest retry window of an outbox job (`NotifyCustomer`: 8 tries over about 11.4 hours; a test pins this).
- Pruning removes rows handled more than 7 days ago, and rows never handled after their redelivery 7 days after they were published again; a reset row waiting for the relay is unpublished and kept. Rows published before this change are marked handled by the migration, so the history is not published again.

**Alternatives.**
- Linking a job to its row: an own payload key through `Queue::createPayloadUsing()` (global static state, a barely documented hook), or the queue's job id stored on the row (another column, and the sync queue returns no id). Hidden context is Laravel's own mechanism for exactly this.
- Redelivery inside `outbox:relay`: one more UPDATE on every run, 17,000 times a day, for a once-a-day concern.
- `failed_at` next to `handled_at`: it would tell success from failure inside the outbox, but nothing reads it today; `failed_jobs` and the error log already record failures. Worth adding when a failure must outlive `failed_jobs` pruning or a dashboard needs per-message outcomes.
- No bound on redeliveries: a never-handled row would get a new copy, and the customer a new email, every day. A bound by age (`created_at`) needs no column, but its effect depends on the ratio of two settings, and a row first published late would get no redelivery at all. The counter says "at most once" directly.

**Consequences.**
- A worker down, or a backlog, for more than 24 hours: the job is still in the queue and one more copy is published, so the customer can get two emails, never more. At least once, as in D5; the reference is the invoice id.
- The mark fails after the job ran (the database is down at that moment): the row is published once more after 24 hours; a second email is possible. The error is reported.
- A row not handled after its redelivery needs a person: reset its `published_at` and `redeliveries` once the cause is fixed. It is reported every hour until then, or until it is pruned 7 days after the redelivery; after that the invoice is still reported (D10).
- Deploying: put the new code in place and restart the worker and the scheduler (`queue:restart` does not restart `schedule:work`), then migrate. Migrating first would leave every row published before the old worker stops unmarked, and redeliver it a day later. Until the columns exist the listener reports its error, the job is unaffected, and `outbox:redeliver` and the pruning fail harmlessly.
- A job class renamed or deleted, like a rotated app key, must stay readable until no row is unpublished or waiting for its redelivery: a row that cannot be unserialized stops the relay (D5).

Sources: [Laravel context and queued jobs](https://laravel.com/docs/13.x/context), [Laravel queue events](https://laravel.com/docs/13.x/queues#job-events).

## D9. The API description is generated from the code

**Context.** A client must know four operations and one strict rule, a UUID `Idempotency-Key` on every POST. A reader should be able to see and try the API without an IDE-specific file.

**Decision.** Scramble, a dev dependency, builds an OpenAPI 3.1 description from the routes, form requests and resources. `make openapi` writes `docs/openapi.json`; the UI with "Try it" runs at `/docs/api` in the local environment only. What the code cannot tell lives in `ApiDocs` classes registered in `config/scramble.php`, not in controllers:
- `Shared\Idempotency\ApiDocs\IdempotencyKeyHeader` adds the header and the 400 to every route behind the `idempotent` middleware;
- `InvoiceErrorResponses` gives each domain exception its status and message;
- `InvoicesOperations` groups the Invoices routes and types `invoiceId` as a UUID.

A controller lists the domain exceptions it lets through with `@throws`.

**Alternatives.**
- Scramble attributes in controllers (the package's own style): the controllers would know the docs tool and repeat the header and the errors on every endpoint.
- A hand-written description in a doc-only folder (swagger-php): full control, but every request and response shape is written twice, and only contract tests would catch a drift.

**Consequences.** A new endpoint is described without extra work, and a new idempotent route gets the header by itself. A new domain exception needs one line in `InvoiceErrorResponses`; a test renders every exception listed there and fails if the documented status differs from the real one. `ApiDocumentationTest` also fails when `docs/openapi.json` is stale. The extensions use Scramble's extension API, which can change while Scramble is 0.x. Without dev dependencies Scramble and its routes are absent.

## D10. An hourly report of invoices stuck in `sending`

**Context.** After D8 two cases still leave an invoice `sending` with nothing reporting it: a failed job nobody retried within the 7 days `failed_jobs` keeps it, and a delivery the provider never confirms. Support had no way to find such an invoice.

**Decision.** `invoices:report-stuck`, hourly, logs one error with the ids of invoices that have been `sending` for more than 24 hours (`--after`). The time an invoice entered `sending` is its `updated_at`: the status is the only column that changes after creation. The command lives in the module's Infrastructure and the module's provider schedules it.

**Alternatives.**
- A `sending_at` column: explicit, but a migration and a second timestamp for the same fact while the status is the only column that changes.
- A `failed` status: the client would see the outcome, but it adds a state and transitions the task does not have.
- Sending again automatically: the email may have gone out already, and D8 already republishes a lost job once.

**Consequences.** A stuck invoice is reported every hour until someone retries its job or the delivery is confirmed. A job still inside its retry window (about 11.4 hours) is never reported. If another column of `invoices` starts to change, `updated_at` no longer means "entered `sending`", and a `sending_at` column takes its place.
