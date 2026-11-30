# INC-17: A test that kills a mutation survivor reached the RED gate after the code it covers
- **Date:** 2026-11-30 (Batch D resume, item 4) · **Severity:** S3 (the behaviour is correct and now tested; the order of rule 3 was broken) · **Status:** open (the owner's ruling, then K-style follow-ups)
- **Detected by:** the agent's controller, which **stopped the batch under rule 11** for the second time. The owner's review gate **didn't** catch it (see below).
- **Evidence:** patches `0011` (`2f34804 feat(scripts): scrub numbering continues and RECORD_ONLY…`) then `0012` (`ef785f4 test(scripts): an empty RECORD_ONLY writes every fixture`) in `/out/20261130T150356Z-base-1ae155385049/`; `/out/ledger/progress.md` "RULE BREACH".

## What happened
- The implementer committed the scrubber feature (`2f34804`), then ran mutation testing.
- Two survivors showed that "an empty `RECORD_ONLY` writes every fixture" had no test. It wrote that test, showed it failing against the mutant, committed it (`ef785f4`), and stopped.
- **The breach:** rule 3, as amended for INC-16, puts the RED gate before any `feat:` commit. Here the code for that behaviour landed before its test.
- **Cause (the controller's own account):** its GREEN instructions said "commit the feat, then run mutation". A survivor-killing test could only ever land after the feat. The implementer followed that protocol and reported everything openly.

## Why the owner's gate missed it, and the fix (Claude)
- Section 4 of `review-gate.sh` only flagged a **single** patch that mixes code and tests. A test-only commit that arrives **after** the `feat:` it covers passed as ORDER 0.
- **New section 5, ORDER-LATE.** For each test-only patch, it collects the identifiers changed by earlier `feat`/`fix`/`refactor`/`perf` patches in the batch: file names, plus the class, enum, trait and interface names from the diff **and** from the changed file itself. It flags the test if it names any of them. `chore` stubs don't count, because a stub before its tests is the intended order.
- **Proof:**
  - On this batch, the gate now reports `[ORDER-LATE] 0012-… after 0011-…, which changed Scrubber` and exits 1. On Batch C's history it flags two late tests (fix-round tests), which Claude rules on as informational.
  - **A bug found while proving it:** the first version printed the finding but reported "0 finding(s)", because section 5 had been inserted after the line that computed the total. A batch whose only problem was a late test would have **passed**. The total now comes from a counter file written by every finding. A self-test case ("a late test alone is counted and fails the gate") pins it.
  - **Self-test: 26 passed, 0 failed.** Five deliberate breaks of the gate each make it fail: the late-test finding disabled; the counter removed; class names from the diff ignored; class names from the changed file ignored; `chore` stubs counted as code. Three of these went **uncaught at first**, until their self-test cases were made independent of the real repository and of each other.

## Owner rulings (decided 2026-11-30: "1–3 as recommended")
1. **The remedy: accept the controller's proposal.**
   - A fresh agent pastes the late test's verbatim failing output against both mutants. History isn't rewritten, so the order stays visible.
   - From now on, **mutation runs on uncommitted code**. If a survivor needs a test, only that test is committed (`test:`) and gated, while the implementation stays uncommitted (stashed) until the gate passes.
2. **Is "the code throws on the value the test says must be accepted" RED? Yes,** if the exception is the specific validation error for that field or value (for example `characters_per_text_token must be positive` for `accepts_one…` under the `<= 1` mutant), raised by breaking that exact boundary. It's a failure on the behaviour itself, unlike "class not found".
3. **Should the gate flag a test that comes after the feat it covers? Yes,** and it does now (above).

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| L1 | Rule on 1–3 | Owner | done 2026-11-30 |
| L2 | Verbatim RED for `ef785f4` against both mutants | Agent | open (Batch D resume, part 2, item 1) |
| L3 | Handoff rule 3: mutation on uncommitted code; survivor tests gated before `feat:`; the RED definition for "throws on an accepted value" | Claude | done 2026-11-30 |
| L4 | Gate section 5 (ORDER-LATE), the counter fix, and their self-tests | Claude | done 2026-11-30 |
