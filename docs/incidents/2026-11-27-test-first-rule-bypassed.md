# INC-12: The test-first rule was bypassed in Task 8, and its "RED" evidence was hollow in Tasks 7 and 8
- **Date:** 2026-11-27 (Batch C) · **Severity:** S2 (a non-negotiable owner rule, which protects every critical test, was broken, and the owner's review missed it) · **Status:** resolved 2026-11-30 (all action items done; a related gap one level down is INC-16)
- **Detected by:** the agent reported the Task 8 breach as a "process deviation", and **the owner** raised it as an incident. Claude read the agent's statement and didn't flag it.
- **Evidence:** `/out/ledger/progress.md` (Deviations 1), `/out/ledger/batch-C/controller-ledger.md:85`, `/out/ledger/batch-C/task-8-report.md:7`, `/out/ledger/batch-C/task-7-report.md:31`, and commit `bee066a`.

## The rule
Handoff rule 3 (the owner's): "Expected values come from the spec, the plan or hand calculation, **never from running the implementation**. **Write the test first and watch it fail.**"

The point of watching it fail: a test that has never failed against missing or wrong behaviour hasn't shown it can detect that behaviour, and its expected values are at risk of being whatever the code produced.

## What happened
1. **Task 8 (dispatcher, flags, slot gate):** the implementer wrote the code first and the tests afterwards. The controller recorded this as "PROCESS DEVIATION (rule 3) … Not reversible", listed mitigations, and **carried on**. It never stopped to ask the owner, although handoff rule 2's wording ("if one seems necessary, stop and ask the owner") shows how the owner treats breaches of non-negotiable rules.
2. **One expected value was taken from the implementation's output.** `AppFlagsTest` asserted `'expires_at' => '2026-11-28 00:00:00.000000+00:00'`, which is PostgreSQL's text rendering, not a value from the spec. The review caught it. `bee066a` replaced it with a comparison against the spec's instant (`2026-11-28T00:00:00Z`, the next 00:00 UTC, §7).
3. **The "RED" evidence for Tasks 7 and 8 was a missing-class error, not a failing assertion:**
   - Task 7: `No class, trait or method named [App\Pixelforge\PixelforgeClient] has been found.`
   - Task 8: the RED was produced *after the fact* by deleting `Dispatcher`/`AppFlags` and showing the same "class not found" error.

   That kind of failure shows only that a class is missing. It proves nothing about any assertion. Every test in the file "fails" that way, including one that asserts nothing useful. So rule 3's "watch it fail" was met in form, not in substance.
4. **What did prove behaviour:** the INC-11 manual mutations (each lock, transaction and ordering property has a named test that fails on the property), and Pest mutation scores of 100% on Task 8's classes (`RequestBudget` 98.15%, one justified survivor). These are strong, but they're **not** what rule 3 asks for. A mutation score shows that *some* test kills each mutant, not that *each* critical test fails on the behaviour it names, and not that its expected values are independent of the code.
5. **Claude's share:** in the owner's review of Batch C, Claude read the agent's statement "Task 8 broke rule 3" and went straight on to the patches and checks, without raising it. The owner had to point it out. That is the review failing at the one thing it exists for: surfacing rule breaches to the person who owns the rules.

## Impact
- **No known wrong behaviour:** the mutation scores and the INC-11 checks pass on the final code.
- **But Task 8's tests (dispatcher, slot gate, flags) and Task 7's (client, request budget) can't be trusted as rule 3 requires** until each critical test is shown to fail on its own behaviour. These are money- and limit-critical paths: the 3-slot cap, daily blocks, the request budget.
- **Trust in the batch reports drops:** a stated "RED" is no longer evidence by itself.

## Root cause
- **The process allowed "RED = class not found".** Nothing in the handoff said what valid RED evidence looks like, and the review skill accepted it.
- **The controller treated a breach of a non-negotiable rule as a deviation it could mitigate on its own,** rather than a stop-and-ask event.
- **The owner's review (Claude) had no step that lists every rule breach and deviation from the handoff first, before looking at code.**
- **Unknown:** why the Task 8 implementer skipped test-first. The agent's report says only "in practice". Action G5 asks for the reason.

## Resolution (G3 decided by the owner on 2026-11-29: any rule breach stops the batch)
- **G1, retroactive proof (agent, Batch D opening).** For every critical test in Tasks 7 and 8 (`PixelforgeClient`, `RequestBudget`, `Dispatcher`, `AppFlags`):
  - keep the class; break **the specific behaviour the test names** (wrong value, removed branch, removed check);
  - run that test and record its failing assertion in the ledger; revert.
  
  A test that doesn't fail is rewritten, test first, from the spec. Any expected value that can't be traced to the spec, the plan or hand calculation is re-derived.
- **G2, what RED means (handoff rule 3, clarified by Claude, 27 Nov):**
  - RED must be **a failing assertion on the behaviour**. "Class not found" doesn't count: write a stub with the real signatures first, so the tests fail on behaviour.
  - Commit the failing tests on their own (`test: …`, RED) **before** the implementation (`feat: …`), so the order shows in the patches and the owner's review can check it.
- **G3 (owner decision): a breach of a non-negotiable rule means stop and ask.** Any breach of handoff rules 1–6 stops the batch at that point. The agent reports it to the owner and continues only on the owner's ruling. No self-mitigation.
- **G4 (Claude, adopted 27 Nov):** the owner's review of every batch starts with a list of every deviation and rule breach in the agent's handoff, each raised explicitly with a recommendation, before any code review.

## Lessons
1. **Evidence must be able to fail.** "RED" that any file produces proves nothing; ask what would have made the evidence different.
2. **Non-negotiable rules can't be mitigated by the party that broke them.** The decision goes to the rule's owner.
3. **The owner's reviewer has to read the agent's report as testimony to check,** not as a summary to accept.

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| G1 | Retroactive per-test RED for Tasks 7 and 8's critical tests (recorded), plus rewrites where needed | Agent (Batch D opening) | done (applied 2026-11-30): extended to Tasks 3, 4 and 5; 151 tests shown failing on behaviour; 17/17 sampled failures reproduced independently; 1 test rewritten test-first; 1 test that contradicted §14.3 fixed |
| G2 | Handoff rule 3: valid RED, stub first, separate `test:` commit before `feat:` | Claude | done 2026-11-27 |
| G3 | Stop-and-ask on any rule breach | Owner (decided 2026-11-29: "yes, stop the batch on any rule breach"), then Claude (handoff rule 11) | done |
| G4 | Owner's review opens with every deviation and rule breach raised explicitly | Claude | adopted 2026-11-27 |
| G5 | Find out why the Task 8 implementer wrote code first (its prompt and transcript), and fix the cause | Agent | done (applied 2026-11-30): the prompt listed "test first" as one rule after a detailed implementation design, and nothing made the order visible. Fixed by splitting the work into a RED dispatch, the controller's gate, and then a GREEN dispatch |
| G6 | Add this record to `docs/incidents/README.md`, and commit it with INC-11 after Batch C is applied | Claude | open |
