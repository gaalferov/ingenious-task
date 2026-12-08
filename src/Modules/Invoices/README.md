# Invoices module

Creates invoices, shows them and sends them to the customer. Requirements: [`TASK.md`](../../../TASK.md). The decisions behind the design, with the alternatives, are in [`docs/decisions.md`](../../../docs/decisions.md).

## API

| Method | Path | Answer |
|---|---|---|
| `POST` | `/api/invoices` | `201` with `Location` and the invoice; `400` without a UUID `Idempotency-Key`; `422` for invalid input |
| `GET` | `/api/invoices/{invoiceId}` | `200` with the invoice; `404` for an unknown or malformed id |
| `POST` | `/api/invoices/{invoiceId}/send` | `202` with the invoice in `sending` (the email goes out asynchronously); `409` if it is not a draft; `422` without product lines; `404`; `400` without a UUID `Idempotency-Key` |

Runnable examples: [`Presentation/invoices.http`](Presentation/invoices.http) (PhpStorm HTTP client).

```json
POST /api/invoices
Content-Type: application/json
Idempotency-Key: <a new UUID for each new request>

{
  "customer_name": "Jane Doe",
  "customer_email": "jane@example.com",
  "product_lines": [{ "product_name": "Hosting", "quantity": 2, "unit_price": 1500 }]
}
```

```json
{
  "data": {
    "id": "019ae1c2-7c1a-7000-8000-00000000000a",
    "status": "draft",
    "customer_name": "Jane Doe",
    "customer_email": "jane@example.com",
    "product_lines": [
      { "product_name": "Hosting", "quantity": 2, "unit_price": 1500, "total_unit_price": 3000 }
    ],
    "total_price": 3000
  }
}
```

## How the requirements were read

- Quantity and unit price are always positive integers, as the invoice structure says, so a create request with zero or a negative value is rejected with 422. An invalid line therefore cannot exist, and "to be sent, an invoice must contain product lines with positive quantity and unit price" comes down to "at least one line" (the domain checks both). A lenient draft with a zero line could never be sent: nothing edits a draft.
- Prices are integers in minor units (cents) with no currency, which the task does not mention. Totals are derived from the lines and never stored.
- A product line takes the product name and unit price from the request, as the invoice structure lists them; the project has no product catalog. Ideally the request would carry a product id from a catalog module (through its `Api`) instead, and the catalog, not the client, would set the name and price. The line would still store them as a snapshot next to the id, because an issued invoice must not change when the catalog does.
- The API takes and answers JSON only: the create request reads a JSON body (sent with `Content-Type: application/json`) and nothing else, not query string or form fields. Names may not be blank, also in Unicode terms (no-break or zero-width spaces only), and may not contain control characters (a NUL byte would otherwise be cut off by the database driver). Every `POST` needs an `Idempotency-Key` header with a UUID (D3).

## Domain model

- `Invoice` is the aggregate root: id, customer, status, product lines, total price. Every rule of the task is checked inside it.
- Value objects validate themselves and cannot exist in an invalid state: `InvoiceId` (UUID), `Name` (1 to 255 characters, no control characters, not blank also in Unicode terms; used for the customer name and the product name), `Customer` (`Name` and `Email`), `Quantity` and `UnitPrice` (1 to 2,147,483,647, the range of the integer columns), `Money` (refuses a total above `PHP_INT_MAX` instead of turning into a float), `ProductLine` (product name, quantity, unit price, total unit price).
- Status transitions, defined in one place (`InvoiceStatus::canTransitionTo()`):

| From | Method | To | Guard |
|---|---|---|---|
| - | `Invoice::draft()` | `draft` | valid value objects |
| `draft` | `send()` | `sending` | at least one product line |
| `sending` | `markSentToClient()` | `sent-to-client` | - |

Any other transition throws `InvalidStatusTransition`.

Layers: `Domain` (no framework, checked by Deptrac), `Application` (use cases as invokable actions: `CreateInvoiceAction`, `SendInvoiceAction`, `MarkInvoiceSentToClientAction`; the `NotifyCustomer` job, the `InvoiceNotifier` port), `Infrastructure` (Eloquent records, repository, the Notifications adapter, the delivery listener, the module's service provider, migrations), `Presentation` (controllers, form request, JSON resource, routes). `Api` is empty until another module needs something from Invoices.

## Sending

`POST /api/invoices/{invoiceId}/send` runs one transaction that touches PostgreSQL only (D5):

1. claim the `Idempotency-Key` (D3);
2. load the invoice with a row lock (`lockForUpdate()`), so a parallel send waits and then gets 409;
3. `Invoice::send()`: `draft -> sending`, at least one product line;
4. record the `NotifyCustomer` job in the outbox (`outbox_messages`) and answer 202.

`outbox:relay` (scheduled every five seconds) publishes recorded jobs to the Redis queue and marks them published. The queue worker runs `NotifyCustomer` on the `invoices` queue: it reads the invoice and, if it is still `sending`, calls the Notifications module through the `InvoiceNotifier` port (subject `Invoice {id}`, the invoice id as the notification's reference). A notification gets 8 attempts over about 11 hours; after that the job is in `failed_jobs` and an error is logged. Re-run it once the cause is fixed:

```bash
make artisan CMD="queue:failed"
make artisan CMD="queue:retry --queue=invoices"
```

## Delivery

The Dummy provider confirms delivery by calling `GET /api/notification/hook/delivered/{invoice id}` (the Notifications module's webhook; locally you call it yourself). The module's listener `MarkInvoiceDeliveredListener` moves a `sending` invoice to `sent-to-client`; a repeat, a `draft` or an id that is not an invoice changes nothing and the webhook still answers 204 (D6).

Locally `make setup` starts a `queue` worker and a `scheduler` next to the app (`make logs` shows them). After a code change, restart the worker with `make artisan CMD="queue:restart"`.

## Validation

Input is checked twice. The form request gives field-level 422 errors in Laravel's format; the value objects enforce the same rules again in the domain, so no caller can skip them. The limits come from the value objects' constants, so each number lives in one place. A rule only the domain can check (a total that would overflow) is mapped to 422 by the module's provider.

## Laravel features used

Service provider (bindings, `loadMigrationsFrom`, `loadRoutesFrom`, exception mapping), form request with array rules (`integer:strict`, `email:filter`, `list`), JSON resource, single-action controllers with `whereUuid()` routes and an explicit route binding of `{invoiceId}` to `InvoiceId` (`Route::bind`), Eloquent records with an enum cast, `HasMany` and `HasUuids` (UUID v7), `DB::transaction`, `Str::uuid7()`, route middleware, `insertOrIgnore`, `MassPrunable` with the scheduler, `lockForUpdate()`, queued jobs configured with attributes (`#[Queue]`, `#[Tries]`, `#[Backoff]`, `#[Timeout]`), `failed_jobs` with `queue:retry` and `queue:prune-failed`, sub-minute scheduling (`everyFiveSeconds()->withoutOverlapping(1)`), the `Encrypter` for outbox payloads. Custom code is limited to the domain (aggregate, value objects, transition table, repository interface), the mapping between records and the aggregate, and the outbox (Laravel has none).

## Failure modes

| Where | What fails | State left | Answer |
|---|---|---|---|
| `POST`, invalid input | form request rejects it | nothing written | 422 with field errors |
| `POST`, a rule only the domain knows (total overflow) | domain exception | nothing written | 422 |
| `POST`, database error while writing the lines | the transaction rolls back | no half-written invoice | 500; the key is free for a retry |
| `POST`, double click or retry after a timeout | the first invoice is committed | the retry with the same key gets the first response | no second invoice (D3) |
| `POST`, two parallel requests with the same key | - | the second waits on the unique index, then replays | one invoice |
| `POST`, same key with a different request (body or query string) | - | nothing written | 422 |
| `POST` without a UUID `Idempotency-Key` | rejected before the controller | nothing written | 400 |
| `GET`, unknown or malformed id | not found / route does not match | - | 404 |
| A stored row with an unknown status | enum cast fails | - | 500; cannot happen through the aggregate, the only writer |
| send, invoice not `draft` / no product lines | domain refuses | unchanged, no outbox row | 409 / 422 |
| send, database error (also while writing the outbox row) | the transaction rolls back | still `draft`, no outbox row, key free | 500; retry with the same key |
| send, response lost after the commit | - | `sending`, one outbox row | the same key replays 202 |
| send, double click with two keys | the second waits on the row lock | `sending`, one outbox row | 409 (four parallel sends on the stack: one 202, three 409) |
| relay not running, or Redis down | rows stay unpublished | `sending` | published when it is back; each failed run is reported |
| relay crashes after the push, before marking the row | the row is published again | `sending`, two jobs | at least once: the second job sends again unless delivery came first |
| worker not running | the job waits in Redis | `sending` | sent when a worker starts |
| Notifications throws (provider down) | the attempt fails | `sending` | 8 tries over about 11 hours, then `failed_jobs` and an error log; `queue:retry --queue=invoices` by hand |
| worker dies during the call | the job stays reserved | `sending` | retried after `retry_after` (90 s); a duplicate email is possible |
| Redis loses data | a published job is gone | `sending` | AOF limits the loss to about a second; `outbox:redeliver` publishes it again once after 24 h (D8) |
| a job still in the queue 24 h after publishing (worker down, or a provider outage stretching its retries) | the job waits in Redis | `sending` | one more copy is published: at most two emails (D8) |
| the mark after the job fails (database down at that moment) | the job ran, the row stays unhandled | `sending` | published once more after 24 h, a second email is possible; the error is reported (D8) |
| still not handled after the redelivery | not sent again | `sending` | an error log with the outbox ids every hour until a person resets the row, or until it is pruned 7 days after the redelivery; then nothing reports it (D8) |
| failed job pruned from `failed_jobs` after 7 days without a retry | - | `sending` | nothing reports it; accepted: an operator retries failed jobs (D8) |
| the job runs when the invoice is no longer `sending` | - | unchanged | the job does nothing |
| webhook for an id that is not an invoice | - | - | 204, debug log |
| webhook repeated | - | `sent-to-client` | 204, nothing changes |
| webhook for a `draft` | - | `draft` | 204, warning log |
| webhook, database error | the listener throws | `sending` | 500; the provider retries |
| delivery never confirmed (the mock sends no webhook by itself; a provider gives up) | - | `sending` | nothing reports it; accepted for now (D8) |
| webhook before the job ran (forged, or the mock hook called too early) | the job skips | `sent-to-client`, no email | accepted with the mock: a real provider reports delivery only after sending, through a signed webhook (D6) |

## Tests

- Domain, plain PHPUnit without the application or a database: the full status table (all nine pairs), value object bounds (0, 1, maximum, maximum + 1, negative, blank, 255 and 256 multibyte characters, bad email), the overflow guard, and the aggregate's transitions.
- Repository on real PostgreSQL: round trip with lines in order, unknown id, UUID v7 ids.
- HTTP: create with and without lines, the 422 cases including wrong JSON types, the overflow, view in the task's format, upper-case ids, 404s, JSON without an `Accept` header.
- Send over HTTP: 202 with one outbox row, 409 for a second send, 422 without lines, 404s, 400 without a key, replay with the same key, and a failing outbox insert that leaves the invoice `draft` and the key free.
- Outbox and relay: a rolled-back caller leaves no row; the payload is encrypted and a tampered one is not published; an invalid `--limit` is rejected; the relay publishes in order, skips published rows, keeps a row unpublished when the dispatch fails and keeps rows published before a failure; a relayed job marks its own row handled (also after a final failure), but not a job of another class, a released job or a job without the context, and a failing mark is reported without breaking the transaction; `outbox:redeliver` resets only rows past the threshold that were never handled and not yet redelivered, logs a warning per row and an error for rows past the bound, and runs hourly; pruning keeps unpublished rows and rows waiting for a redelivery.
- The job with a fake port: notifies a `sending` invoice once, skips other statuses and unknown ids, logs the invoice id when it finally fails, runs on the `invoices` queue, and its whole retry window (41,100 s) ends before `outbox:redeliver` would publish it again. The adapter (plain PHPUnit): reference, recipient, subject and the total in major units.
- Delivery through the real Notifications webhook: `sending -> sent-to-client`, a repeat, an unknown id and a draft (all 204).
- End to end: create, send, relay (the `sync` queue in tests runs the job through the real Notifications facade with a recording driver), webhook, view shows `sent-to-client`.
- Idempotency middleware on test routes: missing and malformed keys, replay, different body, failures that free the key, independent paths, pruning. The parallel case relies on PostgreSQL's `ON CONFLICT` wait; one PHPUnit connection cannot block on itself, so it was checked with two database sessions instead.

## Next steps

- An alert on invoices that stay `sending` for longer than a day: it would report a failed job nobody retried within 7 days and a delivery the provider never confirmed, the two cases nothing reports today (D8). It needs the time an invoice entered `sending`.
- A signed delivery webhook once a real provider is used (D6).
- An inbox (processed message ids) if the provider cannot deduplicate by the reference.
- A product catalog module: a line is created from a product id and a quantity; the name and unit price come from the catalog and are stored on the line as a snapshot.
- With authentication: the user id joins the idempotency scope.
- A PostgreSQL schema per module and CHECK constraints once there are more writers.
