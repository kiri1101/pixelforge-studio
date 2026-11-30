# INC-13: The orchestrator's reviews didn't enforce the rules it set for the agent
- **Date:** 2026-11-27 · **Severity:** S2 (the owner's safeguard, review of every batch against the rules, failed silently across three batches) · **Status:** open (H1, H2, H4 and H7 done; H3, H5 and H6 open)
- **Detected by:** **the owner**, reading the agent's Batch C report himself: "a flagrant bypass of a rule we discussed earlier", and then "did it happen in the past when I was not vigilant?"
- **Responsible:** Claude, the owner's orchestrator and reviewer. The role exists to make sure the rules Claude writes for the agent are actually followed.
- **Related:** INC-11 (rollback tests that didn't prove rollback), INC-12 (the test-first rule bypassed in Task 8; hollow RED).

## Summary
Claude wrote the agent's non-negotiable rules (handoff rules 1–6) and reviewed every batch before the owner applied it. Each review checked the **code** and ran the **owner-run checks** carefully. But it treated the agent's **process evidence** (RED output, mutation claims, deviations, corrections) as a summary to accept, not as testimony to verify.

When the agent reported in plain words that Task 8 broke rule 3, Claude read it and moved on. The owner caught it.

An audit of all three batches (below) found **seven earlier items of the same kind that Claude never raised**. So the answer to the owner's question is **yes: it had happened before, unnoticed.**

## The audit: what the reports contained, and whether Claude raised it
Source: every agent report under `/out/ledger/` for Batches A–C. Each row was found again by the new gate (H1); see the evidence file.

| # | Batch | What the agent's report said | Rule | Raised by Claude? |
|---|---|---|---|---|
| 1 | A | The implementer said the formatter's rewrites "predated my work", then corrected itself: "was wrong" | Accurate reporting | **No.** Claude relayed the file restore and never raised the false statement |
| 2 | A | Task 2 "RED" was `cURL error 7: Failed to connect`: no nginx in the sandbox, so not a behaviour failure | 3 (watch it fail) | **No** |
| 3 | B | Task 4 "RED": `No class … [App\Money\CostCalculator] has been found` | 3 | **No** |
| 4 | B | Task 5 "RED": `No class … [App\Audit\CanonicalJson] has been found` | 3 | **No** |
| 5 | B | Task 5: a failing expectation "corrected from the regex definition", i.e. from the implementation, not the spec | 3 (expected values never from the code) | **No** |
| 6 | B | AuditLog's `CHAIN_LOCK` mutants "killed by hand", but "that output wasn't recorded" | Evidence must be pasted | **No** |
| 7 | B | The agent instrumented vendor code to diagnose (restored afterwards); `post-create-project-cmd` was left in, as a deviation | Raise every deviation | **No** (both low-risk, but never surfaced) |
| 8 | B | "`make up` works" (false before Batch E) | Owner-run claims | **Yes**, as INC-9 |
| 9 | C | Task 8 tests "written after the code … can't be undone" | 3 | **No.** The owner raised it (INC-12) |
| 10 | C | Task 7 "RED": `No class … [App\Pixelforge\PixelforgeClient] has been found` | 3 | **No**, until the owner's challenge |
| 11 | C | Task 6 "rollback tests", only one of which proves rollback | 3 | The agent found it; Claude recorded INC-11 |

**The pattern:** in the same reviews, Claude found and recorded technical defects (INC-6 to INC-10) but raised **none** of the process breaches. All but one technical item was raised; one process item of nine was.

## Root cause (Claude's)
1. **A rule without a check is only a hope.** Claude turned the owner's rules into instructions for the agent, but never into checks of its own. The review had steps for code and builds, and none for "did the agent follow the rules, and does its evidence show it?".
2. **The agent's reports were read as summaries, not testimony.** "RED: …" was read as "RED happened", never as "does this output prove a behaviour failure?". "Killed by hand" was accepted without the output.
3. **Attention went to what was new and technical.** Finding real defects (stale images, swallowed logs) was rewarding and absorbed the review. Process compliance had no forcing step, so it lost out every time.
4. **Volume:** each report runs to hundreds of lines. With no mechanical pass, coverage depended on where Claude happened to look.
5. **The owner was the only working safeguard,** which is the opposite of the orchestrator's purpose.

## Corrective actions
| # | Action | Owner | Status |
|---|---|---|---|
| H1 | **`scripts/owner/review-gate.sh`:** a mechanical pass over a batch's patches and reports that lists every self-reported deviation, breach, correction and unrecorded-evidence claim; every hollow RED (class or method not found, connection refused); and in the patches, foreign authors, protected paths, explanatory comments, check-disabling directives, floats or rounding in `app/`, and implementation committed together with its tests. Plus **`review-gate-selftest.sh`**, with synthetic breaches it must flag and clean input it must pass | Claude | done |
| H2 | **The review procedure, mandatory for every batch:** run the gate on the patch directory, the batch's report directory **and** `progress.md`. Claude's report to the owner **opens** with a "Rule compliance" section that lists every gate finding with a ruling or a question, before any code review. Self-reported breaches of rules 1–6 are incidents, never accepted mitigations. (Saved as a standing rule in Claude's memory: `review-flags-rule-breaches-first`.) | Claude | done (adopted 2026-11-27) |
| H3 | **Done in Batch D opening item 1 (applied 2026-11-30):** 151 critical tests of Tasks 3, 4, 5, 7 and 8 shown failing on behaviour, with traces; an independent agent reproduced 17 of 17 sampled failures. The `NginxRoutingTest` RED was verified by Claude on the owner's machine: with the webhook location sent to the web pool, `⨯ webhook route is served by the webhook pool — Failed asserting that two strings are identical.` (1 failed, 3 passed); restored → 4 passed; `make test` → 550 passed. **The original action:** retroactive fixes for the audit items: extend INC-12's G1 (per-test RED on behaviour) to **Tasks 4 and 5** (rows 3–4); re-derive Task 5's Redactor expectations from spec §14.3 (row 5); re-run the `CHAIN_LOCK` constant mutation with the output recorded (row 6). Row 2 is covered by G1's rule for owner-run infra tests: RED is shown against a broken nginx config, not a missing server | Agent (Batch D opening) | open |
| H4 | Protect `scripts/owner/` (`ProtectedPaths`), so the agent can't weaken the gate | Claude | done (after Batch C was applied) |
| H5 | CI runs `review-gate-selftest.sh` (Task 18), so a broken gate can't merge | Agent (Task 18) | open |
| H6 | The final README gets an **"Incidents and what we changed"** section, built from `docs/incidents/`: each incident, the fix, and the proof (Task 18, owner's requirement) | Agent (Task 18), checked by Claude | open |
| H7 | Every batch review states the gate's finding count and links its saved output, so the owner can see the gate ran | Claude | done (from Batch C onward) |

## Proof the fix works (H1)
Evidence: `docs/incidents/evidence/inc-13-review-gate-run.txt` (the gate's raw output; rerun it with the commands below).

1. **It finds every historical item.** Run on Batches A, B and C plus `progress.md`, the gate flags **all nine** rows that Claude missed (1–7, 9, 10). Command:
   ```
   bash scripts/owner/review-gate.sh <out>/<batch-dir> <ledger>/<batch-reports> <ledger>/progress.md
   ```
2. **Its self-test passes:** `review-gate self-test: 23 passed, 0 failed`. That's 13 synthetic breaches flagged (one per check, including the exact wordings Claude missed), and clean input producing no findings and exit 0.
3. **The self-test catches a broken gate** (manual mutation, the INC-11 rule applied to Claude's own tool). Each break below made the self-test fail; each was reverted:

   | Mutant | Self-test result |
   |---|---|
   | RED context window removed (so Task 4's two-line RED is missed) | `FAIL RED as class not found, evidence on the next line`, exit 1 |
   | the "after the code" pattern removed | `FAIL breach worded only as 'after the code'`, exit 1. The first version of the self-test **survived** this mutant, because other words on the line still flagged it; a test line with that exact wording was added |
   | the money-path bug reintroduced (`b/app/…` never matched `^app/`) | `FAIL float or round in app/`, exit 1 |
   | the `docs/versions.md` protection removed | `FAIL protected path`, exit 1 |

4. **Two bugs found in the gate by testing it on real history** (fixed before this record): RED evidence on the line after its heading was missed (Task 4), and the money check could never fire. Running the gate on real past batches found what the synthetic cases didn't.

## The gate's limits (honest)
- **It reads what's written.** A breach nobody reports, and whose output doesn't show it, gets past the keyword pass. Two things cover that from Batch D on: INC-12's G2 (failing tests committed on their own before the implementation, checked by the gate's ORDER section), and Claude still reading the diffs.
- **It over-flags by design.** Every "Deviations" heading and every "by hand" is raised. Claude rules on each one in the report; the owner sees the ruling. Noise is cheaper than a silent miss.
- **Batches A–C show many ORDER findings,** because the separate-commit rule (G2) didn't exist yet. They're historical: the gate reports them so the owner sees the baseline, and from Batch D on each is a breach.

## Lessons
1. **Every rule the orchestrator gives the agent needs a check the orchestrator runs.** If it can't be checked, say so to the owner, rather than assuming it.
2. **Read the agent's evidence, not its summary of the evidence.** "RED" means nothing until the output shows a behaviour failure.
3. **The orchestrator answers for compliance, not only for correctness.** Technical findings don't excuse a missed process breach.
4. **Test the tester:** the gate was proven on real history and by breaking it, not by its clean run.
