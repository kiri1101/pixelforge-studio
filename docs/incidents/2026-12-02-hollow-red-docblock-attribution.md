# INC-20: A test without valid RED, prose in a docblock, and wrong model attribution
- **Date:** 2026-12-02 (Batch D resume part 3, Task 10) · **Severity:** S3 (all caught before any `feat:` commit; the attribution is wrong in published history) · **Status:** open
- **Detected by:** the controller (the two commits); Claude (that rule 11 applied, the gate's blind spot, the attribution question)
- **Evidence:** `/out/ledger/batch-D/inc-20/` (the original commits as patches, the stash copy, the author list); export `20261202T051627Z-base-2b68569aa5a6`

## What happened
1. **`6f498af`, no valid RED (rule 3).** The test file named a class that existed only in the stash, so Pest aborted the whole file. Its only RED was against a mutant.
2. **`7f02684`, prose in a docblock (rule 1).** The controller held its gate and asked, but offered a rewrite so that the exported patches would hold no violation, before any breach was recorded.
3. **Wrong attribution.** The controller matched Batch D's commits to the model recorded in each subagent's transcript. It reports 39 commits labelled Opus 5.5 that Sonnet 5.5 wrote. The line came from its own briefs; no owner rule asked for it.

## Root cause
- **The rule's wording (Claude's).** Handoff rule 3 asked for "verbatim RED against the mutant" and had no stub step for a class that exists only in the stash. Read literally, it allowed `6f498af`.
- **The briefs** didn't repeat rule 1, and they dictated a model name.
- **The owner's gate (Claude's)** skipped every line starting with `/**`, so it reported 0 findings on `7f02684`.
- **Claude's ruling on `6f498af`** called it a near-miss and allowed a reset first. Under rule 11's "however small" it was a breach. Corrected the same day.

## Resolution
- Evidence saved and exported first. Then `5c307b1` (stub, `@var` only) and `915fe4b` (tests) replaced the pair.
- Handoff: stub first for stash-only classes; evidence before repair; truthful attribution; docblock scan before each commit.
- The comment check moved to `scripts/owner/comment-lines.awk`, covering docblock prose, continuation lines and trailing comments.
- **Found while fixing it:** the first version had a broken pattern, so the check crashed, reported nothing and **the gate passed**. A check that can't run is now a `GATE-ERROR` finding.

## Verification (Claude)
- In the agent's container: the test file is the same blob as in `ba3efab` (`2dc67b5`); the stub differs only in the docblock; the stash is still `4cd0eb0b`; the tree is clean.
- Gate: the original stub gives 1 COMMENT finding. The seven exports before it give 0.
- Self-test: 39 passed. Removing any one of the six comment rules fails it, and so does disabling `GATE-ERROR`.
- **Not verified by Claude:** the stub RED re-run (15 assertion failures) and the 39-commit count, which are the controller's.

## Lessons
1. A check must fail closed. This is the third vacuous pass (the gate's counter in INC-17, the empty mutation run in INC-18).
2. Record and export before repairing, or the repair removes the evidence.
3. Attribution is a factual claim, so it needs a source like any other.

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| P1 | Evidence, export, rewrite | Agent | done |
| P2 | Handoff wording | Claude | done |
| P3 | Gate: docblocks, fail closed, self-test | Claude | done |
| P4 | Decide: leave the 39 published labels and disclose them in the README, or rewrite history | Owner | open |
| P5 | Keep the docblock scanner in `/out/ledger/` and run it before every commit | Agent | open |
