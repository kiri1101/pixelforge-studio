# INC-16: Tests written during GREEN were committed without pasted RED, and a redaction was widened beyond the spec
- **Date:** 2026-11-29/30 (Batch D, opening items 1 and 3) · **Severity:** S3 (no wrong behaviour shipped; two owner rules not met; one design decision taken without the owner) · **Status:** open (the owner's rulings below)
- **Detected by:** the agent's opus task reviewer (the RED gap), then the controller, who **stopped the batch under rule 11**. Claude, in the owner's review (the widened redaction).
- **Evidence:** `/out/ledger/progress.md` "RULE BREACH"; `/out/ledger/batch-D/item-3-report.md` (Mutation section); `/out/ledger/batch-D/item-3-review.md`; commits `2c0ab7f` (tests) and `0005` (`fix(audit): redact query strings from every URL`).

## 1. The breach (rules 3 and 8)
- **What happened:** in item 3 (the real pricing shape), the RED phase was clean and passed the controller's gate. During GREEN, mutation testing left 4 boundary survivors. The implementer added 4 tests (`rejects_zero_characters_per_text_token`, `accepts_one_character_per_text_token`, `rejects_negative_token_counts`, `accepts_zero_image_tokens_per_reference`) in `2c0ab7f` and reported having "showed RED on each mutant".
  - One test has **no RED at all**.
  - The other three are **paraphrased**, not pasted output.
- **Why:** the controller's RED gate covered only the RED phase. Tests written during GREEN went straight into commits within the same dispatch.
- **Also:** the reviewer **approved** item 3 while raising the gap as a ⚠️. A rule gap was treated as a remark, not a blocker.
- **What was not affected:**
  - every other critical test of item 3 has verbatim RED;
  - both expected values were hand-checked by the reviewer and re-checked by Claude: `0.44821875` = (115×5 + 0 + 6450×40 + 8000×12.5) ÷ 10⁶ × 1.25, and 3/5 = ⌊4 × 0.85⌋/⌈4 × 1.15⌉.

## 2. Rule 11 worked (the first real exercise of INC-12 G3)
- The controller stopped at once after item 3: no further item, fix round or commit after `8c0d334`.
- It wrote a `RULE BREACH` entry with the rule, evidence, its own share and a proposed remedy, exported the patches, and waited.
- That is exactly the behaviour the owner decided on 2026-11-29. In Batch C the equivalent breach (INC-12) was "mitigated" silently and carried on.

## 3. A redaction widened beyond the spec (found in the owner's review)
- **What happened:** item 1 found a Redactor test that kept `?sig=` on a signed URL under a key other than `image_url`, contradicting §14.3. The fix (`0005`) went further: **every `http(s)://…` inside any string** in evidence and operational logs now loses its query string, **including URLs inside prompts and the reference URLs a user submits**.
- **Why it matters:**
  - §14.1 keeps prompts and reference URLs in the evidence tier, i.e. as submitted. §14.3 only requires stripping **signed image URLs**.
  - Stripping them changes what the evidence records about a request, and gives little protection: the same values are stored on the generation row, which a resend needs anyway.
  - This is a design choice the spec doesn't make, so under rule 8 it should have been an open question, not a fix.
- **Not a security regression:** the change only removes more. But it does reduce how faithful the evidence is.

## Owner rulings (decided 2026-11-30: "1–5 as recommended")
1. **The breach remedy:** accept the agent's proposal, plus one addition.
   - **(a) Retroactive RED:** a fresh agent pastes verbatim RED for the 4 `2c0ab7f` tests against their mutants, and adds the two value traces.
   - **(b) GREEN-phase tests:** a test written during GREEN ends the dispatch and comes back through the RED gate before the `feat:` commit.
   - **(c) The addition:** a reviewer may not approve a task with an unresolved rule gap. A ⚠️ on rule 3 or rule 8 is a blocker.
2. **Rule 11, reading:**
   - Applying a remedy the owner has already prescribed (item 1's retroactive work) **doesn't** stop the batch.
   - Anything that needs a choice the spec or plan doesn't make **does** stop it, as an open question (rule 8). The widened redaction is in that category.
3. **The redaction scope:** narrow it. Strip query strings from URLs **in Pixelforge-originated objects** (`image_url`, and any URL-valued field of a provider response or webhook). Keep the user's prompt text and `reference_images` verbatim in the evidence tier, as §14.1 says. Record this as a spec clarification of §14.3.

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| K1 | Rule on 1–3 above | Owner | done 2026-11-30: "1–5 as recommended" |
| K2 | Verbatim RED and traces for the 4 `2c0ab7f` tests | Agent | open (Batch D resume, item 1) |
| K3 | GREEN-phase tests, the reviewer-blocker rule, how rule 11 applies, and value sources, all in the handoff | Claude | done 2026-11-30 |
| K4 | Redaction scope: narrow per K1 (spec §14.3 clarification), test first | Agent | open (Batch D resume, item 2) |
| K5 | The review gate ignores its own saved output files when scanning reports (they caused recursive HOLLOW-RED noise) | Claude | done 2026-11-30 |
