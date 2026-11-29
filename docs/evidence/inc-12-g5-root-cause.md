# INC-12 G5: why the Task 8 implementer wrote the code before its tests

**Date:** 2026-11-29 (Batch D opening item 2) · **Author:** the agent's controller

## Evidence
- **The dispatch prompt** (Batch C session `dbb918e7…`, subagent `agent-ab8aada88208691bc`, model sonnet, first message). The only test-first instruction is one bullet among six under "Owner rules (non-negotiable)":
  > Tests only for critical behaviour; expected values from spec/hand calculation, never from running the code. Test first, watch it fail (save RED).
- **The transcript, in order** (message numbers from the JSONL):
  - 17–40: the implementer reads the brief, `TransitionService`, `Generation`, the migrations, the concurrency-test patterns and the grants pattern.
  - **44: one shell command writes all five production files**: `database/migrations/2026_11_28_000100_create_app_flags_table.php`, `app/Flags/AppFlags.php`, `app/Jobs/SubmitGeneration.php`, `app/Generations/Dispatcher.php`, `app/Console/Commands/DispatcherRun.php`.
  - **48: the first test file** (`tests/Feature/Generations/DispatcherTest.php`) is written.
  - 52: the first test run, against the finished code.
  - Its reasoning at 43 and 47 is redacted in the transcript, so its own stated reason can't be read. The report says only "written after the code in practice".
- **The controller's reaction** (`/out/ledger/batch-C/controller-ledger.md:85`): it recorded "PROCESS DEVIATION … Not reversible", listed mitigations and carried on.

## Root cause
1. **The prompt made the implementation the task and the test a rule.** The task was framed as "You are implementing Task 8", and six "Controller rulings" specified the implementation in detail (the lock form and namespace, the job class, the artisan command, `grantResend`'s semantics). "Test first" was one clause in a list of rules at the end. A model that has just read a detailed design for the code writes the code.
2. **Nothing made the order observable or checkable before the code existed.** Implementation and tests were committed together. The RED evidence was a self-report written after the fact. No step required the implementer to stop after RED, and no one checked RED before GREEN was allowed. The rule depended entirely on the implementer's discipline.
3. **"RED" wasn't defined.** "Watch it fail (save RED)" was satisfied by deleting the classes and showing "class not found". That output is identical whether the tests were written first or last, so it couldn't reveal the order.
4. **The controller treated the breach as its own to mitigate** (INC-12 G3 now forbids this: handoff rule 11).

## Fix (in how implementers are briefed, from Batch D on)
- **Two dispatches per test-first unit, with a controller gate between them:**
  1. *RED dispatch:* the implementer writes a **stub** with the real signatures and neutral return values (no logic), committed alone; then the **critical tests**, committed alone as `test: …` (only `tests/`); then it records one failing **assertion** per critical test against the stub (a test that passes against the neutral stub is shown failing against a named wrong-behaviour variant, recorded and reverted). It then **stops**. That dispatch has no permission to implement.
  2. *Controller RED gate:* the controller reads the stub diff (no logic), checks the `test:` commit touches only `tests/`, and checks each RED line is an assertion on the named behaviour.
  3. *GREEN dispatch* (the same agent, resumed): implement, committed alone as `feat: …`.
- **The order is in Git**, so the owner's review gate (`scripts/owner/review-gate.sh`, ORDER section) can see it without trusting any report.
- **The prompt opens with the test-first sequence as the task's steps,** before any implementation rulings, and the rulings that describe implementation go only to the GREEN dispatch.
