---
name: phpstan-burndown
description: Fix a Larastan / PHPStan error correctly at level max without hiding it. Use when `make analyse` fails or a change introduces a static-analysis error.
disable-model-invocation: true
---

# PHPStan / Larastan error ritual

Larastan runs at **level max** (`phpstan.neon`) with **no baseline**. The trap is
making `make analyse` green by hiding the error - a new `ignoreErrors` entry, a
`@phpstan-ignore` comment, a `mixed` cast or a wider type - instead of fixing it.
"`make analyse` is green" is only proof when nothing was hidden.

## The exact sequence (do every step, in order)

1. **Fix the real error** in code: a precise type, a narrowed value, a generic
   in the docblock (`Collection<int, Invoice>`), an intersection type for a mock
   (`MockObject&Interface`). Read the error identifier (`method.notFound`,
   `argument.type`) before choosing the fix.
2. Only for a genuine Larastan / framework limitation: a single-line
   `@phpstan-ignore <identifier>` with a comment that says why. Never a
   baseline, never a path-wide `ignoreErrors`, never a bare `@phpstan-ignore-line`.
3. `make lint-fix` - Pint pass on the change.
4. `make analyse` - must print `[OK] No errors`. If not, go back to step 1.
5. **Verify nothing was hidden:** `git diff` shows no new `@phpstan-ignore`
   without a reason comment, no change to `phpstan.neon`, and no type widened to
   `mixed` just to silence an error.

## Done criteria

`make analyse` prints `[OK] No errors` AND step 5 holds. Report both facts
explicitly before claiming done - "analyse green" alone is not enough.

## Notes

- Configs: Pint in `pint.json`, PHPStan in `phpstan.neon`, module boundaries in
  `deptrac.yaml` (`make deptrac`).
- Run everything through `make`; PHP is not installed on the host.
