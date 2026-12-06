# Invoices module

Creates invoices and shows them; sending them to the customer comes next. Requirements: [`TASK.md`](../../../TASK.md). The decisions behind the design, with the alternatives, are in [`docs/decisions.md`](../../../docs/decisions.md).

## API

| Method | Path | Answer |
|---|---|---|
| `POST` | `/api/invoices` | `201` with `Location` and the invoice; `400` without a UUID `Idempotency-Key`; `422` for invalid input |
| `GET` | `/api/invoices/{invoice}` | `200` with the invoice; `404` for an unknown or malformed id |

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
- Value objects validate themselves and cannot exist in an invalid state: `InvoiceId` (UUID), `Name` (1 to 255 printable characters, not blank also in Unicode terms; used for the customer name and the product name), `Customer` (`Name` and `Email`), `Quantity` and `UnitPrice` (1 to 2,147,483,647, the range of the integer columns), `Money` (refuses a total above `PHP_INT_MAX` instead of turning into a float), `ProductLine` (product name, quantity, unit price, total unit price).
- Status transitions, defined in one place (`InvoiceStatus::canTransitionTo()`):

| From | Method | To | Guard |
|---|---|---|---|
| - | `Invoice::draft()` | `draft` | valid value objects |
| `draft` | `send()` | `sending` | at least one product line |
| `sending` | `markSentToClient()` | `sent-to-client` | - |

Any other transition throws `InvalidStatusTransition`.

Layers: `Domain` (no framework, checked by Deptrac), `Application` (`CreateInvoice` use case), `Infrastructure` (Eloquent records, repository, the module's service provider, migrations), `Presentation` (controller, form request, JSON resource, routes). `Api` is empty until another module needs something from Invoices.

## Validation

Input is checked twice. The form request gives field-level 422 errors in Laravel's format; the value objects enforce the same rules again in the domain, so no caller can skip them. The limits come from the value objects' constants, so each number lives in one place. A rule only the domain can check (a total that would overflow) is mapped to 422 by the module's provider.

## Laravel features used

Service provider (bindings, `loadMigrationsFrom`, `loadRoutesFrom`, exception mapping), form request with array rules (`integer:strict`, `email:filter`, `list`), JSON resource, `apiResource()->only()->whereUuid()->middlewareFor()`, Eloquent records with an enum cast, `HasMany` and `HasUuids` (UUID v7), `DB::transaction`, `Str::uuid7()`, route middleware, `insertOrIgnore`, `MassPrunable` with the scheduler. Custom code is limited to the domain (aggregate, value objects, transition table, repository interface) and the mapping between records and the aggregate.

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

## Tests

- Domain, plain PHPUnit without the application or a database: the full status table (all nine pairs), value object bounds (0, 1, maximum, maximum + 1, negative, blank, 255 and 256 multibyte characters, bad email), the overflow guard, and the aggregate's transitions.
- Repository on real PostgreSQL: round trip with lines in order, unknown id, UUID v7 ids.
- HTTP: create with and without lines, the 422 cases including wrong JSON types, the overflow, view in the task's format, upper-case ids, 404s, JSON without an `Accept` header.
- Idempotency middleware on test routes: missing and malformed keys, replay, different body, failures that free the key, independent paths, pruning. The parallel case relies on PostgreSQL's `ON CONFLICT` wait; one PHPUnit connection cannot block on itself, so it was checked with two database sessions instead.

## Next steps

- Send and delivery: `POST /api/invoices/{invoice}/send` with the same `Idempotency-Key` rule; the use case opens one transaction for the atomic `draft -> sending` and a notification job on the `database` queue connection (a transactional outbox), then `202`. A `WebhookDeliveredEvent` listener moves `sending -> sent-to-client`, tolerating unknown ids and repeats.
- Recovery of an invoice stuck in `sending`.
- A product catalog module: a line is created from a product id and a quantity; the name and unit price come from the catalog and are stored on the line as a snapshot.
- With authentication: the user id joins the idempotency scope.
- A PostgreSQL schema per module and CHECK constraints once there are more writers.
