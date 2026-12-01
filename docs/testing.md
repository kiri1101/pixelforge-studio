# How critical tests are written here

The owner's rule (handoff rule 3, INC-12): tests exist only for critical behaviour (spec §12), and each one has to prove it can fail on the behaviour it names.

## The order, visible in Git
1. **Stub** (`chore(<scope>): stub … for RED`): the real signatures, neutral return values, no logic. Only production paths (`app/`, `database/`, `scripts/`…).
2. **Failing tests** (`test(<scope>): …`): only `tests/`. Each critical test file declares `covers(...)`.
3. **Implementation** (`feat(<scope>): …` or `fix(<scope>): …`): only production paths.

The owner's review gate (`scripts/owner/review-gate.sh`) flags any commit that mixes production code and tests (ORDER), and any test-only commit that arrives after the `feat:`/`fix:` it covers (ORDER-LATE, INC-17).

## What counts as RED
- **A failing assertion on the behaviour the test names**, pasted per test into the batch report. **Verbatim:** the lines the test runner prints, never a paraphrase or a summary (INC-16).
- **Not RED:** "class not found", "method not found", a `TypeError`, a syntax error, or any error that every test in the file would produce.
- A "nothing happens" test that passes against the neutral stub is shown failing against a named wrong-behaviour variant of the stub, which is then reverted.
- Behaviour that already exists (a test added later) gets its RED the same way: break the specific behaviour in the production code, record the failing assertion, revert.

## Expected values
They come from the spec, the plan, `docs/facts.md`, a recorded fixture, or a hand calculation written out in the report, **never from running the code**.
- A design constant the spec doesn't give (a lock number, the `[redacted]` marker, a scrub rule) may cite **a recorded ruling**, with its ID and date (owner ruling, 30 Nov). Where an outside source exists, it is cited instead (Pixelforge's docs: `Authorization: Bearer`; `Retry-After` in seconds).
- Tests refer to lock constants **by name** (`AuditLog::CHAIN_LOCK`), never by value.

## Mutation testing
- `vendor/bin/pest --mutate --covered-only --parallel --exclude-group=infra --class='<Class>'` on each critical class. Every surviving mutant is killed by a sharper test or justified in writing.
- **Mutation runs on the uncommitted implementation** (INC-17). The `feat:` or `fix:` is committed only when every survivor is killed or justified.
- **A test written during GREEN** (for example to kill a surviving mutant) **ends that dispatch** (INC-16). Only that test is committed (`test: …`); the implementation is stashed, so the test's verbatim RED is shown against the committed code with the mutant or a named break applied. It goes back through the controller's RED gate; only then is the implementation restored and the `feat:` or `fix:` committed.
- "The code throws on a value the test says must be accepted" counts as RED only if the exception is the specific validation error for that field or value, raised by breaking that exact boundary (owner ruling, 30 Nov).
- **Pest never removes a transaction, a lock or a write ordering** (INC-11). For each such property, remove it by hand, record which named test fails and that it fails on the property itself, and revert.

## Review
A reviewer can't approve a task with an unresolved rule gap (INC-16). A missing or paraphrased RED, a missing value trace, or anything else under the owner's rules 1–8 is a **blocker**, never a remark.
