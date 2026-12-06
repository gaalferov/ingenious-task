# Decisions

Architecture decisions of this repository, oldest first. Each entry gives the context, the decision, the alternatives that were considered and the consequences. An entry is not rewritten later; a new entry supersedes it.

## D1. A framework-free `Invoice` aggregate with an enum transition table

**Context.** `TASK.md` states invariants: an invoice is created only as `draft`, is sent only from `draft`, becomes `sent-to-client` only from `sending`, needs product lines with positive quantity and unit price to be sent, and derives its totals. Domain-Driven Design is preferred, and the module has to stay clear when more modules join.

**Decision.** `Invoice` is a plain PHP aggregate root. Product lines are value objects inside it; id, name, email, quantity, unit price and money are self-validating value objects, and `Customer` groups a name and an email. One `Name` value object holds the rule for both the customer name and the product name (1 to 255 printable characters, not blank); if the two ever need different rules, it splits into two. The status graph lives in one place, `InvoiceStatus::canTransitionTo()`. Eloquent models are persistence records in Infrastructure, mapped to and from the aggregate by the repository. Deptrac forbids `Illuminate\*` in the Domain.

**Alternatives.**
- `spatie/laravel-model-states` on an Eloquent model. A good choice where the Eloquent model is the aggregate (the style of Spatie's "Laravel Beyond CRUD"): state classes and transition configuration come for free. It does not fit a framework-free domain: the state lives on the model through a cast; `transitionTo()` assigns the new state and calls `save()` itself, which fights a conditional update owned by the repository (the send step needs one); the package docs warn against a hyphen in a state name, while the task's status is `sent-to-client`; and it adds a runtime dependency. Three states and two transitions do not pay for it. If the states gain their own behaviour later, the State pattern can move into the Domain as plain classes.
- An Eloquent model as the aggregate with enum guards. The least code, but the rules can be bypassed through `update()` or the `lines()` relation, and every test of a rule needs the framework and a database.

**Consequences.** More code than Active Record: the repository maps records to the aggregate. The domain tests are plain PHPUnit without the application or a database. The send step can put its compare-and-set into the repository.

Sources: [laravel-model-states introduction](https://spatie.be/docs/laravel-model-states/v2/introduction), [serializing states](https://github.com/spatie/laravel-model-states/blob/main/docs/working-with-states/02-serializing-states.md), [Laravel Beyond CRUD](https://spatie.be/index.php/courses/laravel-beyond-crud/intro).

## D2. The module owns its schema

**Context.** In a modular monolith a module should own its tables and be removable without leaving schema behind.

**Decision.** The Invoices migrations live in `src/Modules/Invoices/Infrastructure/Database/Migrations` and are loaded by the module's service provider with `loadMigrationsFrom()`. The original migrations were moved unchanged: Laravel records only the file name, so nothing runs twice; schema changes go into new migrations. One database, schema `public`, tables prefixed with the module name, foreign keys only inside the module, and no other module reads these tables. The provider is not deferred, otherwise it would never load the migrations and routes.

**Alternatives.**
- Keep `database/migrations` (the Laravel default): simpler, but nothing shows which module a table belongs to.
- A PostgreSQL schema per module: stronger isolation, but `migrate:fresh` and `RefreshDatabase` drop tables only in the `search_path` schemas, so it needs configuration for no gain with two tables.
- CHECK constraints for positive quantity and price: defence in depth, but Blueprint has no API for them (raw SQL) and the aggregate is the only writer.

**Consequences.** Larastan reads migrations from both folders (`databaseMigrationsPath`). The two options above stay open if more writers or modules appear.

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
- A request behind the middleware runs in one database transaction, so it must not call the network. The send use case owns its own transaction: the atomic `draft -> sending` and a notification job dispatched to the `database` queue connection, so the job row commits with the status (a transactional outbox from stock Laravel); it answers 202. Behind the middleware that transaction nests as a savepoint, and the middleware adds only the key row. A job dispatched to redis or sync inside it would escape a rollback, so those connections are not used there.
- A stored response keeps a copy of the customer's name and email for 24 hours.
- The scope is method, path and key, because the project has no authentication. With authentication the user id must join the scope and the unique index; otherwise a client that knows another client's key and request body could read that response.
- The local Docker stack runs no scheduler; production runs `schedule:run` from cron.

Sources: [the IETF draft](https://datatracker.ietf.org/doc/draft-ietf-httpapi-idempotency-key-header/), [Stripe idempotent requests](https://docs.stripe.com/api/idempotent_requests).

## D4. JSON for every `/api` response

**Context.** Laravel renders errors as JSON only for `Accept: application/json` or XHR requests. A plain curl got a 302 redirect on a validation error and an HTML 404 for a malformed id.

**Decision.** `shouldRenderJsonWhen()` in `bootstrap/app.php` renders everything under `api/*` as JSON. The Invoices module maps its own domain exceptions in its provider (invalid data 422, unknown invoice 404) and does not report them to the log, because they are client errors; the Domain knows nothing about HTTP.

**Alternatives.** Documenting "send an `Accept` header"; a middleware in the module that forces the header (custom code for a framework feature).

**Consequences.** One application-wide rule in the global bootstrap; the Notifications 404 for an unknown action is JSON too. The create request validates only the JSON body (`validationData()`), so query string and form fields are ignored, and the Idempotency-Key fingerprint covers everything that is read.
