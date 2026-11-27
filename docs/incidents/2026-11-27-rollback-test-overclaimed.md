# INC-11: A session outage exposed rollback tests that didn't prove rollback
- **Date:** 2026-11-27 (Batch C, Task 6) · **Severity:** S3 (no wrong code shipped; one safety property was untested) · **Status:** resolved in the agent's working tree (to be committed in Batch C)
- **Detected by:** the agent, while recovering from an interrupted session · **Resolved by:** the agent
- **Evidence source:** the agent's report and its ledger section "Task 6: interruption and recovery" (`/out/ledger/progress.md`). Claude read the resulting test file in the agent container and recomputed the control test's charge by hand.

## Summary
- **An outage interrupted the agent's session** while the re-review of Task 6's fix round 1 (`db86752`) was running. No verdict came back.
- **Recovering, the agent checked the claim the re-review was meant to settle:** fix round 1 called all four tests in `TransitionRollbackTest.php` "rollback tests". The agent removed the `DB::transaction` wrapper from `TransitionService::apply()` and ran them.
  - **Only one failed, and for the wrong reason:** `AuditLog::evidence()`'s "inside a transaction" guard threw first, so the assertions about the stored row never ran.
  - **The other two passed with the transaction removed:** both reject bad input before any write, so they say nothing about rollback.

## Impact
- **No production defect:** the transaction wrapper was present and correct.
- **But the atomicity of a money transition** (a charged row plus its evidence rows commit together or not at all, spec §5.3) was proven only indirectly, through an unrelated guard. If that guard ever changed, losing the transaction would have passed every test.
- **Reported as 100% mutation (181/181)**, so the gap was invisible in the numbers.

## Root cause
1. **The mutation score has a blind spot.** Pest's mutators change operators, conditions and return values. None removes a `DB::transaction(...)` wrapper, so 100% says nothing about atomicity.
2. **The fix-round report labelled tests by intent, not by proof.** No reviewer checked that each "rollback test" fails when rollback is removed.
3. **The re-review that would have checked was the step the outage cut off.** The process held up, though: the agent didn't mark Task 6 done without a verdict.

## Resolution (agent, in `TransitionRollbackTest.php`; no production change)
- **The trigger test now proves the rollback on its own.** It catches the exception and asserts the stored state *first*: still `submitting`; `charge`, `cost`, `pixelforge_id` and `rates` null; no audit rows. Only then does it assert the exception.
- **The two float tests were renamed** to say what they prove: `…_is_rejected_before_any_write`.

## Verification (the agent's, as reported)
- Unchanged code: 4/4 pass.
- Transaction removed: the trigger test fails on the real property (`'submitting'` expected, the row committed as `'succeeded'`).
- Transaction removed **and** the AuditLog guard disabled: it still fails the same way.
- Both broken versions reverted. Full suite 455/455, phpstan 0 errors, pint clean, `TransitionService` mutation 181/181.
- **Claude's check:** the control test's expected charge, `0.086096875`, is right by hand: (103×5 + 765×10 + 1100×40 + 1337×12.5) ÷ 10⁶ × 1.25.

## A rule broken along the way
The agent added three explanatory code comments to the test file. That breaks the owner's rule: no explanatory comments in code; the *why* lives in the spec, tests and ADRs. The test names already say what each test proves. **Removed before commit** (action E2).

## Lessons
1. **For atomicity, locking and ordering properties, run a manual mutation:** remove the transaction, the lock or the ordering, and confirm that a named test fails *on the property itself*. A mutation score can't vouch for code its mutators don't touch.
2. **"This test proves X" is a claim that needs evidence,** in the form of a run where X is broken.
3. **After an interruption, resume from the last verified state, not the last action.** The agent did this well: it re-asked the open question instead of assuming the re-review had passed.

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| E1 | Manual-mutation rule for atomicity, lock and ordering properties, added to handoff rule 3 | Claude | done 2026-11-27 |
| E2 | Remove the three explanatory comments from `TransitionRollbackTest.php` before committing | Agent | open |
| E3 | Apply E1 to the remaining atomicity claims: Task 7's budget, Task 8's slot gate (`pg_advisory_xact_lock`), and Task 5's chain lock | Agent | open (Batch C) |
| E4 | Add this record to `docs/incidents/README.md` and commit it after the Batch C patches are applied | Claude | open |
