# INC-19: Expected values invented during GREEN to kill mutation survivors
- **Date:** 2026-12-01 (Batch D resume part 3, Task 10) · **Severity:** S3 (stopped before any `feat:` commit; nothing merged) · **Status:** open (the owner's rulings)
- **Detected by:** the implementer flagged it as a concern; the controller **stopped the batch under rule 11** (the third time rule 11 has worked as intended).
- **Evidence:** patch `0012` (`6aa8446`, `SubmitSurvivorTest::the_uncertain_cause_names_the_http_status_of_the_reply`, expecting `http_0`, `http_500`, `http_409`) in `/out/20261201T212251Z-base-2b68569aa5a6/`; `/out/ledger/progress.md` "RULE BREACH"; the uncommitted implementation, copied to `/out/ledger/batch-D/p3-green/stash-implementation.diff`.

## What happened
- To kill 5 mutation survivors on an `uncertain_cause` ternary in `OutcomeHandler`, the implementer **invented a naming scheme**, `http_<status>` (it was `network_error` before), and wrote a test asserting it.
- **The spec and plan name only `stale` and `exception`.** §6.4 says the network-error/timeout row sets `uncertain_cause` but gives no value.
- **Two rules broken:** rule 3 (expected values must come from the spec, the plan or a hand calculation, never from the implementation) and rule 11's reading of 30 Nov (a choice the spec doesn't make stops the batch).

## Found alongside it (none acted on; listed for the owner)
1. The `audit.anomaly` payload keys in the same test (`kind => 'suspected_bug'`, `http_status`, `body`) come from existing code, not from the spec or a ruling.
2. The code was simplified **after** the mutation runs and behaviour breaks. All that evidence describes an earlier version and must be re-run.
3. `OutcomeHandler::handle()` gained a required third argument (the job), against the plan's two-argument contract.
4. A `202` whose body has a missing or unknown `status` now throws, ending in T6. No row of §6.4 covers that case.

## Follow-up, self-reported by the agent (1 Dec)
- The breach report missed more unsourced values in the same commit: the operational log event `job.budget_wait`, and the payload keys `generation_id` (on `job.run` and `job.budget_wait`) and `seconds` (on `job.budget_wait`).
- The spec only said that heartbeats go to `job.*`.
- The agent raised it under the new rule 3 paragraph instead of keeping the assertions.
- **Owner ruling:** the shape is now in spec §14.1, so the tests have a source.

## Why it keeps happening (pattern with INC-16 and INC-17)
Mutation survivors create pressure to write *some* test that kills them. When the spec doesn't define the behaviour a survivor exposes, the shortest path is to define it in the test. That's specification by mutation testing. The lesson: **a survivor on unspecified behaviour is a question for the owner, not a test to write.**

## The owner's review (Claude)
- **Gate:** 114 findings. The real ones are this breach and its four findings.
- **3 EMPTY-MUTATION hits:** the known invalid run from INC-18, kept in the record and marked invalid. Historical.
- **2 ORDER-LATE hits were false positives:** `0010` and `0012` use `FakeTransport` as a test tool, but they `cover` the Task 10 classes.
- **Gate refined:** when a test declares `covers(...)`, only the covered classes count.
  - On this batch: 0 ORDER-LATE.
  - The real late test from Batch D part 1 is still flagged.
  - The self-test gained a "uses a tool, covers another class" case (28 passed).
  - Ignoring `covers()` fails it (`26 passed, 2 failed`). A first attempt at that break looked "uncaught" only because a Python rewrite on Windows had changed the line endings rather than the logic; reapplied with `sed`, it's caught.

## Owner rulings (decided 2026-12-01: "1–6 as recommended"; now in spec §6.4, the plan's Task 10 and handoff rule 3)
1. **`uncertain_cause` vocabulary (spec §6.4):** `timeout`, `network_error`, `http_<status>`, `exception`, `stale`.
2. **A `202` with a missing or unknown `status`:** T6 plus `audit.anomaly` (`suspected_bug`); merge `pixelforge_id` and `rates` if present. Never fail it.
3. **`audit.anomaly` payload:** `kind`, `http_status`, `body` (redacted per §14.3).
4. **`OutcomeHandler` keeps two arguments** and returns an `Outcome` value; only the job calls `release()`.
5. **The remedy:**
   - a tests-only commit aligns the tests with rulings 1–3, with RED re-gated;
   - then GREEN is redone from scratch on the final code: behaviour breaks, manual mutations, the four mutation runs (non-zero counts), the gates;
   - then the `feat:` commit and its review, then Task 11.
6. **New rule (handoff rule 3):** a mutation survivor on behaviour the spec doesn't define **stops the batch** as an open question. Never kill it by defining the behaviour in a test.

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| N1 | Rule on 1–6 | Owner | done 2026-12-01 |
| N2 | Flip the PROPOSED blocks to rulings; add rule 6 to the handoff | Claude | done 2026-12-01 |
| N3 | The remedy (5) | Agent | open |
| N4 | Gate: `covers()`-scoped ORDER-LATE, with its self-test | Claude | done 2026-12-01 |
