---
name: ddd-modeling
description: Design a module's domain model before writing code - ubiquitous language, invariants, aggregates, value objects, state transitions, events, use cases, failure modes, layer layout. Use when starting a new module or a feature that changes a module's rules; the result is a short design for the user to approve, then the code, then the ddd-reviewer agent.
---

# DDD modeling ritual

Pragmatic DDD: model the rules the requirements state, keep everything else plain.
Sources: Evans, *Domain-Driven Design*; Vernon, *Implementing Domain-Driven Design*
(chapter 10, aggregate rules). Write each step as a short table in the design
document - not as code.

## The sequence (do every step, in order)

1. **Language.** From `TASK.md`, list the nouns, verbs and states with one-line
   meanings. These become class, method and enum names; no synonyms later.
2. **Invariants.** Copy every rule from the requirements verbatim, one per row, with
   the column "enforced by" left to fill in step 3.
3. **Aggregates.** Group what must be consistent in one transaction into one
   aggregate; the root enforces the invariants of step 2. Keep it small, reference
   other aggregates by id, use eventual consistency between aggregates.
4. **Value objects.** Every concept with a rule (money, quantity, email, id) gets a
   self-validating, immutable value object. DTOs only at boundaries (API data,
   HTTP request and response).
5. **State transitions.** A table: from state, intention method, to state, guard,
   who triggers it (user, webhook, scheduler).
6. **Events and contracts.** What the module raises inside (domain events, past
   tense), what it publishes in its `Api`, what it consumes from other modules'
   `Api`. A call to another module goes through a port the module owns.
7. **Use cases.** One per user intention: input, aggregate method called,
   transaction boundary, ports used, output.
8. **Failure modes.** For each use case and each integration point: where it can
   fail, what state is left, how it recovers (retry, idempotency, outbox,
   reconciliation). This table goes into the README later.
9. **Layout.** Map every class to `Api`, `Application`, `Domain`, `Infrastructure` or
   `Presentation`, with the interface owned by its consumer; update `deptrac.yaml`
   layers if the module needs internal rules (for example Domain may not depend on
   `Illuminate\*`).
10. **Pragmatism check.** For every pattern in the design, write the reason it exists
    here. Drop the ones without a reason.

## Done criteria

The user approved the design (steps 1-10). After the implementation, run the
`ddd-reviewer` agent on the module and fix or justify every finding before the PR.
