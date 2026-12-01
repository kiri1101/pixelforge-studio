# INC-18: A mutation run checked nothing and still reported success
- **Date:** 2026-12-01 (Batch D resume part 3, item 2) · **Severity:** S3 (a near-miss: caught before it was used as evidence; nothing shipped on it) · **Status:** resolved
- **Detected by:** the agent's controller, while recording the run · **Evidence:** `/out/ledger/batch-D/p3-item-2-green.txt` (lines 36–38, the run kept and marked invalid), `/out/ledger/batch-D/controller-ledger.md:135`

## What happened
- The controller ran `pest --mutate --class=App\Pixelforge\FakeTransport` through its own wrapper, which passed the command through `eval`. That **stripped the backslashes**, so the class matched nothing.
- Pest printed `0 Mutations for 0 Files created`, reported `"result":"passed"`, and **exited 0**.
- The controller noticed the zero count, marked the run invalid in the ledger, and reran with the class single-quoted: `Mutations: 9 untested, 17 tested`. The 9 untested matched the 9 accepted equivalents, by ID.

## Why it matters
- A mutation run is the evidence that tests can catch broken code. **A run that mutates nothing passes by definition**, and its exit code and "passed" result look exactly like real success.
- If nobody had looked at the count, "item 2 mutation: passed" would have gone into the record with no evidence behind it.
- **The same batch found two related scoping traps,** which waste time or mislead:
  - `--everything` silently empties the `--class` list (pest-plugin-mutate `MutationTestRunner.php:156`), so a run meant for one class mutated three and took about 114 minutes;
  - `covers()` limits which tests count toward a class's score, so tests without `covers(X)` never kill X's mutants. That's why an earlier run reported 165 "survivors" in classes the selected tests didn't fully cover.

## Resolution
- **Handoff rule 3 (Claude):**
  - a reported mutation result must show a non-zero mutant count per targeted class; zero means invalid;
  - never run it through `eval` or a re-parsing wrapper; single-quote `--class`;
  - don't combine `--class` with `--everything`; mind `covers()`.
- **Owner's review gate (Claude), section 2b, EMPTY-MUTATION:**
  - it flags any report line showing `0 Mutations for 0 Files`, `Mutations: 0 tested` or `"mutations": 0`;
  - **proof:** on the agent's real ledger it flags the invalid run (`p3-item-2-green.txt:36`). Self-test **28 passed, 0 failed**. With the check disabled, the self-test fails (`27 passed, 1 failed`).

## What went well
The controller kept the invalid run in the record, marked it as such, and explained the cause, instead of quietly replacing it. That's the honest-reporting rule working.

## Lessons
1. **A check that can pass without checking anything isn't a check.** Every gate needs a "did it actually run?" signal: mutant counts, test counts, finding counts (compare INC-17's counter bug in the review gate).
2. **Don't re-parse commands through a shell layer you don't control.** Quoting is where silent failures hide.

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| M1 | Handoff rule 3: non-zero mutation counts, no `eval`, scoping traps | Claude | done 2026-12-01 |
| M2 | Gate section 2b (EMPTY-MUTATION), self-test and mutant | Claude | done 2026-12-01 |
