# INC-12 G1 / INC-13 H3: retroactive RED on behaviour (Batch D opening item 1)

**Date:** 2026-11-29 · **Base:** agent `8a08550` (owner `716bcc2`)

## What was done
For every critical test of Tasks 3, 4, 5, 7 and 8, the class was kept and **the specific behaviour the test names was broken** in the production code (a wrong value, a removed branch, a removed check). Then that one test was run, its failing assertion recorded, and the break reverted (`git status --porcelain` empty after each). Every expected value is traced to the spec, the plan, a fact, a recorded fixture or a hand calculation. The per-test tables follow, one section per task group.

| Group | Classes | Critical tests | Fail on their behaviour | Not failing |
|---|---|---|---|---|
| Task 3 | `Scripts\Scrubber` | 39 | 39 | 0 |
| Task 4 | `CostCalculator`, `Estimator`, `UsdFormatter`, `Decimal` | 22 | 21 + 1 rewritten | 1 (rewritten, `f178bef`) |
| Task 5 | `CanonicalJson`, `Redactor`, `BindingSummary`, `AuditLog`, `ChainVerifier`, `OperationalLogger`, grants | 31 | 31 | 0 |
| Task 7 | `PixelforgeClient`, `RequestBudget`, `NumberPreservingJson`, `PricingRefresher` | 42 | 42 | 0 |
| Task 8 | `Dispatcher`, `AppFlags` | 17 | 17 | 0 |

## Outcomes that changed code or tests
1. **`EstimatorTest::rejects_negative_reference_count` didn't fail** when the Estimator's own guard was removed: `CostCalculator`'s negative-token guard threw the same exception. Rewritten test-first (`f178bef`, tests only): the pricing body has 0 image tokens per reference, so only the Estimator's guard can refuse −1/−2. RED with that guard disabled: `Failed asserting that exception of type "InvalidArgumentException" is thrown.`
2. **`RedactorTest.php:29` contradicted spec §14.3.** It asserted that a signed image URL under a key other than `image_url` is stored **with** its signature (from the plan's Task 5 interface). §14.3: "Signed image URLs: only the host and path, without the query or signature." The spec wins. Fixed test-first: `dc20959`, `da759c2`, `66f2a20` (tests), `574d8d3` (fix): every http(s) URL in any string value loses its query and fragment. That also completes Batch C item 7's second half (the recorded-fixture sweep). Mutation `Redactor` 48/48.

## Traces
- **Task 6 `wasIgnored` (T10):** the corrected expectation follows **the spec's table**. §4.1 T10 is `queued → processing/succeeded/failed (provider code)`, so T10 from `queued` is allowed (`wasIgnored = false`); the original expectation `$from === Status::Queued` treated every `queued` row as ignored, which was the error. RED: breaking T10's from-status in `TransitionService` fails that case with `Failed asserting that true is identical to false.`
- **`RedactorTest` re-derived from §14.3:** above. Where §14.3 gives no value (the `[redacted]` marker; where a `whsec_` token ends inside a string), the value is a design choice and listed as untraced below.
- **`AuditLog::CHAIN_LOCK` ±1:** full output in the Task 5 section ("CHAIN_LOCK ±1, by hand, full output"). Both changes fail `appends_hold_the_chain_head_advisory_lock` (`Failed asserting that 5200000002 is identical to 5200000001.`, and the `…000` case). The ±1 changes pin the constant; that the lock is held is pinned by removing the lock call (`0 is identical to 1`).

## Values with no spec, plan or calculation source (for the owner's ruling)
These are **design constants or decisions**, recorded in earlier controller rulings or reports, not taken from running the code. The handoff's rule 3 lists only spec, plan or hand calculation, so the owner decides whether a recorded ruling is an acceptable source.
- Scrubber (Task 3): the identifier guard `[a-z]{2,10}_[A-Za-z0-9]{12,}`, the "last 8 characters of the key" check, the header allowlists, the `", "` join of multi-value headers, and `run()`'s output, file format and exit codes (Batch C item 5 rulings and fix round).
- Audit (Task 5): the `[redacted]` marker; the end of a `whsec_` token inside text; the advisory-lock number `5_200_000_001`; how §14.3's categories map to key names.
- Client (Task 7): `Authorization: Bearer` (still Batch C's open question); `Retry-After` as an HTTP date or a negative number gives null; the `start`/`end` usage query names; an empty `reference_images` is omitted; `PricingRefresher` throws on a failed fetch; status 0 for transport failures.
- Dispatcher (Task 8): the gate namespace `1100000100` (§17 leaves namespaces to the plan, and the plan gives no numbers).

## Owner-run: `NginxRoutingTest` RED against a broken config (INC-13 row 2)
Its Batch A "RED" was `cURL error 7` (no server). From Git Bash, repo root, with a clean tree:
```
docker rm -f pixelforge-infra 2>/dev/null
make test-infra                                   # baseline: 4 passed
sed -i 's/fastcgi_pass php_webhook;/fastcgi_pass php_web;/' docker/nginx/app.conf
git diff docker/nginx/app.conf                    # exactly one line, in location /webhooks/
make test-infra                                   # rebuilds pixelforge-dev:local (compose's tag)
git checkout -- docker/nginx/app.conf
git status --porcelain                            # empty
make test-infra                                   # 4 passed again
```
Expected on the broken config (predicted, not yet seen): `webhook route is served by the webhook pool` fails on its assertion (`X-Pool` is `'web'`, expected `'webhook'`), and the other three pass. `make test-infra` uses `compose run --build`, which builds and tags the image `pixelforge-dev:local` (the name in `compose.dev.yml`); no separate `docker build` is needed.

## Independent reproduction (controller-dispatched verifier)
16 sampled rows plus the `CHAIN_LOCK` +1 change, re-applied by a fresh agent: **17 of 17 failed as recorded**. The only difference is one assertion line number in `removes_cookie_headers` (recorded 57, now 58), because `dc20959` added a `use` line to `RedactorTest.php` after the audit ran. The table is in Appendix E.

---

# Appendix A: Tasks 3 and 4 (agent report, verbatim)

## Item 1a report: Tasks 3 and 4 (retroactive RED on behaviour)

Scope: `tests/Unit/Money/{CostCalculator,Estimator,UsdFormatter,Decimal}Test.php` (22 tests) and `tests/Unit/Fixtures/ScrubTest.php` (39 tests). Every break was a one-line (or, where marked COMPOUND, two-line) production edit, run with `vendor/bin/pest <file> --filter='<name>'`, then `git checkout -- <file>`. After every break `git status --porcelain` printed nothing. No test file was edited and nothing was committed.

Sources used below: Plan T4 = `/spec/superpowers/plans/2026-11-26-pixelforge-studio-phase-1.md` Task 4 Steps 1-3; Plan T3 = Task 3 Interfaces and Step 1; Spec = `/spec/superpowers/specs/2026-11-26-pixelforge-studio-design.md`.

How to read "failing assertion": the verbatim first line of the Pest failure message and the test-file line number. Money tests assert `->isEqualTo(...)->toBeTrue()`, so their message is the generic `Failed asserting that false is true.` The line number is the assertion on the expected value. Exception-type tests report `Failed asserting that exception of type "InvalidArgumentException" is thrown.`

## 1. Money tests

### CostCalculatorTest (`app/Money/CostCalculator.php`)

| test (dataset) | break (before → after) | failing assertion | expected values → source |
|---|---|---|---|
| docs_worst_case_vector | CostCalculator:24 `dividedByExact(1_000_000)` → `dividedByExact(100_000)` | line 37: `Failed asserting that false is true.` | 0.373875000 and 0.46734375. Plan T4: "`providerCost` equals `BigDecimal::of('0.373875000')`... `charge(…, '1.25')` equals `'0.46734375'`"; Spec §5.2 "Test vector: ... `0.373875000`, charged `0.46734375`". Hand: (115×5 + 1530×10 + 6450×40 + 8000×12.5)/10⁶ = (575 + 15300 + 258000 + 100000)/10⁶ = 0.373875; ×1.25 = 0.46734375. |
| each_token_type_alone (all 4 cases: text, image, output, reasoning) | same `100_000` break | line 44, all four cases: `Failed asserting that false is true.` | Plan T4: "`{text:1}` → `0.000005`; `{image:765}` → `0.00765`; `{output:6450}` → `0.258`; `{reasoning:3780}` → `0.04725`". Hand: 5/10⁶; 765×10/10⁶ = 0.00765; 6450×40/10⁶ = 0.258; 3780×12.5/10⁶ = 0.04725. |
| rates_with_more_decimals_stay_exact | same `100_000` break | line 58: `Failed asserting that false is true.` | Plan T4: rate `"12.5005"`, `{reasoning:1}` → `0.0000125005`. Hand: 12.5005/10⁶ = 0.0000125005. |
| zero_usage_costs_zero | line 24 `->dividedByExact(1_000_000)` → `->plus(1)->dividedByExact(1_000_000)` | line 62: `Failed asserting that false is true.` | Plan T4 "`zero_usage_costs_zero`"; hand: 0 tokens × any rate = 0. |
| rejects_float_rates | Decimal.php: float guard disabled (`if (false)`) and `BigDecimal::of((string) $value)`. (With only the guard disabled the library throws its own non-`InvalidArgumentException`, and the test fails with the same message.) | line 84: `Failed asserting that exception of type "InvalidArgumentException" is thrown.` | Plan T4 "a rate passed as a PHP float → `InvalidArgumentException`"; F3 "`rejects_float_rates` asserts that a float input throws"; Spec §5.1 "no float anywhere". |
| uses_given_markup_not_config | CostCalculator:30 `multipliedBy($markup)` → `multipliedBy(BigDecimal::of("1.25"))` | line 75: `Failed asserting that false is true.` | Plan T4 "markup `"1.30"` → `charge(BigDecimal::of('1'), '1.30')` equals `1.30`"; hand: 1 × 1.30. |
| rejects_negative_token_counts (all 4 datasets) | CostCalculator:14 `if ($tokens < 0)` → `if (false)` | line 113, each of input_text_tokens / input_image_tokens / output_tokens / reasoning_tokens: `Failed asserting that exception of type "InvalidArgumentException" is thrown.` | Not in the plan or spec: added to kill mutants. A token count cannot be negative (Spec §2.1 usage counts); the expected exception follows from the input (-1). Hand reasoning accepted. |

### DecimalTest (`app/Money/Decimal.php`)

DecimalTest is not in the plan (added to kill mutants). Values are traced to Spec §5.1 "`BigDecimal` from strings and integers; no float anywhere" and to hand reasoning on the inputs.

| test (dataset) | break | failing assertion | expected values → source |
|---|---|---|---|
| accepts_strings_and_ints_exactly | Decimal:18 `BigDecimal::of($value)` → `BigDecimal::of($value)->toScale(2, \Brick\Math\RoundingMode::Down)` | line 9: `Failed asserting that false is true.` | '12.5005' stays 12.5005, `7` stays '7': Spec §5.1; hand. |
| passes_big_decimals_through | Decimal:11 `return $value;` → `return BigDecimal::of((string) $value);` | line 17: `Failed asserting that two variables reference the same object.` | Pass-through of the same instance: hand reasoning (identity of the input). |
| rejects_floats_and_other_types, case "float" (1.5) | inserted `if (is_float($value)) { return BigDecimal::zero(); }` before the BigDecimal branch | line 47: `Failed asserting that exception of type "InvalidArgumentException" is thrown.` (also fails case "whole float") | Spec §5.1 "no float anywhere"; F3. |
| same, case "whole float" (2.0) | same break | line 47, same message | same |
| same, case "null" | inserted `if (is_null($value)) { return BigDecimal::zero(); }` | line 47, same message (only this case fails) | Spec §5.1: only strings and integers. |
| same, case "array" | inserted `if (is_array($value)) ...` | line 47, same message (only this case fails) | same |
| same, case "bool" | inserted `if (is_bool($value)) ...` | line 47, same message (only this case fails) | same |

### EstimatorTest (`app/Money/Estimator.php`)

| test (dataset) | break | failing assertion | expected values → source |
|---|---|---|---|
| docs_example_maximum | Estimator:107 (max bound) `one()->plus($pricing['variance'])` → `one()->minus(...)` | line 12: `Failed asserting that false is true.` | 0.46734375. Plan T4: "a 400-ASCII-character prompt, `1536x1024`, `high`, 2 references → `max` equals `0.46734375`"; Spec §5.2 test vector. Hand: t = 100, max text = ceil(115) = 115; 0.373875 × 1.25. |
| minimum_uses_codepoints_and_floor | (a) min bound `minus` → `plus` (min text becomes 115); (b) `$reasoning['min']` → `$reasoning['max']` in the min price; (c) `$text['min']` → `$text['max']` in the min price | line 18, all three: `Failed asserting that false is true.` | 0.35778125. Plan T4: "(85×5 + 1530×10 + 6450×40 + 1000×12.5)/10⁶ × 1.25 = 0.286225 × 1.25 = `0.35778125`". Hand: 425 + 15300 + 258000 + 12500 = 286225; /10⁶ = 0.286225; ×1.25 = 0.35778125. NOTE: this test's input (ASCII, floor(100×0.85) = 85 exactly) cannot tell `floor` from `ceiling`, or code points from bytes. Those parts of its name are killed by the next test, not this one. |
| estimate_counts_codepoints_not_bytes | (a) `mb_strlen($prompt, 'UTF-8')` → `strlen($prompt)`; (b) min `Floor` → `Ceiling`; (c) max `Ceiling` → `Floor` | (a) line 24: `Failed asserting that two arrays are identical.` with -`'min' => 212, 'max' => 288` / +`'min' => 850, 'max' => 1150`. (b) same line, min 213 instead of 212. (c) same line, max 287 instead of 288. | ['min' => 212, 'max' => 288]. Plan T4: "`t = ceil(1000/4) = 250`, max text tokens `ceil(250×1.15) = 288`, min `floor(250×0.85) = 212`"; F4 (code points). Hand: 250 × 1.15 = 287.5 → 288; 250 × 0.85 = 212.5 → 212. The byte-based result is 1,150 (4000/4 = 1000; ×1.15). |
| dropdown_option_maximums (low, medium, high) | (a) `$reasoning['max']` → `$reasoning['min']` in the max price; (b) output table lookup forced to 'high'; (c) t-rounding `Ceiling` → `Floor` | (a) line 30, all 3 cases fail; (b) line 30, low and medium fail (high passes, as it should); (c) line 30, all 3 cases fail. Each: `Failed asserting that false is true.` | low 0.03844375, medium 0.12338125, high 0.45713125. Plan T4: "`low` max = `0.03844375` (= (55 + 7650 + 16800 + 6250)/10⁶ × 1.25), `medium` = `0.12338125`, `high` = `0.45713125`. Hand-calculated: t = 9, max text tokens = ceil(9 × 1.15) = 11." Hand check: low = (55 + 7650 + 420×40 + 500×12.5)/10⁶ × 1.25 = (55 + 7650 + 16800 + 6250) = 30755 → 0.030755 × 1.25 = 0.03844375. Medium = (55 + 7650 + 66000 + 25000) = 98705 → 0.098705 × 1.25 = 0.12338125. High = (55 + 7650 + 258000 + 100000) = 365705 → 0.365705 × 1.25 = 0.45713125. |
| rejects_float_variance | Estimator:76 `Decimal::of($pricingBody['text_token_variance'])` → `BigDecimal::of((string) ...)` | line 84: `Failed asserting that exception of type "InvalidArgumentException" is thrown.` | Spec §5.1 "no float anywhere"; F3. |
| rejects_float_rates_in_pricing_body | Estimator:69 `Decimal::of(...['output_tokens'])` → `BigDecimal::of((string) ...)` | line 98: `Failed asserting that exception of type "InvalidArgumentException" is thrown.` | same |
| rejects_negative_reference_count (-1, -2) | see section 3: NOT FAILING under the single-site break | n/a | Hand: negative references are meaningless (Spec §2.1 "max 4", count ≥ 0). |
| rejects_unknown_size_and_quality (size, quality, both) | the `isset` check replaced by two fallbacks (`$quality = 'high'` if unknown reasoning; `$size = '1536x1024'` if unknown output) and `if (false)` | line 137, all three cases: `Failed asserting that exception of type "InvalidArgumentException" is thrown.` | Spec §2.1 sizes `1024x1024`, `1536x1024`, `1024x1536`, qualities `low`, `medium`, `high`; '999x999' and 'ultra' are outside both sets (hand). |
| zero_references_add_no_image_tokens | Estimator:32 `* $referenceCount` → `* max($referenceCount, 1)` | line 66: `Failed asserting that false is true.` | 0.44756875. Not in the plan (mutant-killing). Hand: t = 9, text 11; (55 + 0 + 258000 + 100000)/10⁶ = 0.358055; ×1.25 = 0.44756875. Spec §5.2 "Image tokens = 765 × references". |

### UsdFormatterTest (`app/Money/UsdFormatter.php`)

| test | break | failing assertion | expected values → source |
|---|---|---|---|
| display_rounds_half_up_to_four_decimals | (a) `HalfUp` → `Down`; (b) → `Up`; (c) → `HalfDown`; (d) `toScale(4` → `toScale(3` | (a) line 9: `Failed asserting that two strings are identical.` -`'$0.3912'` +`'$0.3911'`; (b) line 11: -`'$0.0000'` +`'$0.0001'`; (c) line 10: -`'$0.0001'` +`'$0.0000'`; (d) line 9: -`'$0.3912'` +`'$0.391'` | `$0.3912`: Plan T4 Step 3 "`display('0.39118750000')` = `$0.3912`"; Spec §5.4 "4 decimals... everything else rounds half-up". `$0.0001` for 0.00005 (exact half, up) and `$0.0000` for 0.00004999: hand (0.00005 is the tie, 0.00004999 is below it). |
| display_max_rounds_up | (a) `Ceiling` → `HalfUp`; (b) → `Down`; (c) `toScale(3` | (a) line 15: -`'$0.4572'` +`'$0.4571'`; (b) same; (c) line 15: -`'$0.4572'` +`'$0.458'` | `$0.4572`: Plan T4 Step 3 "`displayMax('0.45713125')` = `$0.4572` (ceiling)"; Spec §5.4 "A maximum rounds up". `$0.4571` for 0.4571: hand (already 4 dp, ceiling is a no-op). |
| full_is_exact | `return '$'.$value;` → `'$'.$value->toScale(4, RoundingMode::HalfUp)` | line 20: -`'$0.3911875'` +`'$0.3912'` | `$0.3911875`: Plan T4 Step 3 "`full('0.3911875')` = `$0.3911875`"; Spec §5.4 "Full precision in the breakdown". `$1.2500` for 1.2500 (trailing zeros kept): hand. A break aimed only at the `1.2500` line was not found: the first break fails on line 20 and never reaches line 22. |

## 2. ScrubTest (`scripts/scrub.php`, `Scripts\Scrubber`)

General traces. Plan T3 Step 1: `scrub_replaces_ids_and_signed_urls`: "the output has none of those substrings, has stable placeholders `gen_FIXTURE_1` and `evt_FIXTURE_1`, and its URL has no query string"; `scrub_fails_if_real_pattern_remains`: "a value matching `/(gen|evt)_[A-Za-z0-9]{8,}/` after scrubbing → exception". Spec §13.1 "A scrub step replaces account-identifying values; webhooks are re-signed with a test secret; and a check fails if any real ID or URL remains." Spec §14.3 "Signed image URLs: only the host and path, without the query or signature." Spec §2.1 webhooks: "HMAC-SHA256 of `"<t>.<raw body>"`". Plan T3 Interfaces: "Webhooks are re-signed with the test secret `whsec_test_fixture`". For tests added later to kill mutants, the expected values are derived by hand from the test input (a placeholder number is the order of first appearance, and so on).

Short names used below: IG = `IDENTIFIER_GUARD` constant (scrub.php:35); UG = `URL_GUARD`; TS = `TIMESTAMP`.

| # | test (dataset) | break (before → after) | failing assertion (first line; `⏎` = continues) | expected values → source |
|---|---|---|---|---|
| 1 | scrub replaces ids and signed urls | (a) placeholder `'%s_FIXTURE_%d'` → `'%s_FIX_%d'`; (b) `[?\#]` → `[?]` in URL_TAIL; (c) `$this->placeholders[$m[0]] ??=` → `=`; (d) URL replacement returns `$match[0]` not `$match[1]`; (e) counter shared for both prefixes; (f) ID regex `(gen\|evt)` → `(gen)`; (g) `https?` → `https` | all line 33, `Failed asserting that two arrays are identical.` (a) -`'Location' => '.../gen_FIXTURE_1'` +`'.../gen_FIX_1'`; (b) -`'fragment_only' => 'https://cdn.example.test/c.png'` (fragment kept); (c) `'id'`/`'other'` placeholders wrong (non-stable mapping); (d) `Location` keeps `?sig=`; (e) `evt` numbering wrong; (f) `Pixelforge-Event-Id` not replaced; (g) -`'plain_http' => 'fetch http://cdn.example.test/a.png now'` +`'...a.png?x=1 now'` | `gen_FIXTURE_1`, `evt_FIXTURE_1`, URL without query: Plan T3. `gen_FIXTURE_2`/`evt_FIXTURE_2`, `gen_FIXTURE_3`: hand (per-prefix counters in order of first appearance: gen_abc 1, gen_def 2, gen_ghi 3; evt_xyz 1, evt_uvw 2). Fragment and `http` URLs stripped: Spec §14.3 (host and path only) and hand. |
| 2 | scrub fails if real pattern remains | (a) GUARD `{8,}` → `{20,}`; (b) `=== 1` → `=== 2`; (c) message text changed | (a), (b) line 60: `Exception [RuntimeException] not thrown.`; (c) line 60: `Failed asserting that 'Scrubbed recording is dirty.' [ASCII](length: 28) contains "Scrubbed recording still contains an id"` | Plan T3 (above). Input key `gen_realid12345` is 12 alphanumerics, so it matches `{8,}` and is not rewritten (the ID regex only rewrites values/keys... see note 1 below). Message text: not in plan or spec; pinned by the test only. |
| 3 | scrub failure does not echo the leaked value | (a) message made to include `json_encode($scrubbed)`; (b) `=== 1` → `=== 2` | (a) line 73: `Expecting 'Scrubbed recording still cont…:"x"}}' not to contain 'realid12345'.`; (b) line 73: `Expecting '' not to be ''.` | Spec §14.3/§13.1 spirit (the leaked value must not be re-exposed in logs): hand. The `evt_realid12345` input is 8+ alphanumerics (12). |
| 4 | scrub refuses strings it cannot process | (a) `?? throw ...` → `?? ''`; (b) message changed to `'x'` | (a) line 80: `Exception [RuntimeException] not thrown.`; (b) line 80: `Failed asserting that 'x' [ASCII](length: 1) contains "Scrubber could not process a string value."` | Hand: `"gen_abc \xB1"` is invalid UTF-8, so `preg_*` with `/u` returns null. Spec §13.1 (fail rather than emit an unscrubbed recording). |
| 5 | scrub keeps empty objects as objects | (a) `(object) $this->walk(...)` → `$this->walk(...)`; (b) `instanceof stdClass` branch disabled | (a) line 87: -`'{"body":{"id":"gen_FIXTURE_1","metadata":{},"list":[]}}'` +`'...,"metadata":[],"list":[]}}'`; (b) line 87: +`'{"body":{"id":"gen_abc",...'` | Hand: `{}` must stay `{}` and `[]` stay `[]` (an empty object re-encoded as an array would alter the recorded shape; Plan T3 "Each holds `status`, `headers`, `body`"). |
| 6 | sign is an hmac of the timestamp and the raw body with the test secret | (a) payload `$timestamp.'.'.$rawBody` → `$rawBody`; (b) secret changed; (c) `sha256` → `sha1` | line 93, all three: `Failed asserting that two strings are identical.` | The expected value is computed in the test as `hash_hmac('sha256', '1764201600.{"type":"ping"}', 'whsec_test_fixture')`: Spec §2.1 "HMAC-SHA256 of `"<t>.<raw body>"`", Plan T3 secret `whsec_test_fixture`, format `t=<unix>,v1=<hex>`. The 64-hex regex is hand (SHA-256 = 64 hex chars). |
| 7 | fixtures from one pass share placeholders across files | (a) `ksort($recordings)` removed; (b) fresh `new self` per recording | (a) line 104: -`'{"id":"gen_FIXTURE_1","status":"queued"}'` +`'...gen_FIXTURE_2...'`; (b) line 105: -`'{"id":"gen_FIXTURE_2","status":"succeeded"}'` +`'...gen_FIXTURE_1...'` | Hand: sorted names are create_202 (A0001 → 1), get_succeeded (B0002 → 2), webhook_succeeded (evt → evt 1, B0002 → 2). Shared numbering across files lets a fixture's ID cross-reference stay consistent (Spec §13.1 stable placeholders; Plan T3 "stable placeholders"). |
| 8 | raw_body keeps number literals, whitespace and key order byte for byte | (a) raw text round-tripped through `json_encode(json_decode(...))`; (b) whitespace collapsed | (a) line 117: `Failed asserting that two strings are identical.` -`'{ "rate": 12.50, ...` +`'{"rate":12.5,"r":5.0e-6,"c":5,"e":100,"d":0.12345678901234568,...'`; (b) line 117: whitespace differs | Spec §2.1: signature is over the raw body, so raw text must be kept exactly; F3/§5.1 decimals must not pass through float (`12.50`, `0.000005`, `0.1234567890123456789`). Hand on the input literal. |
| 9 | raw_body re-encodes only the string tokens the scrub changes | (a) always re-encode (`false ? $match[0] : json_encode`); (b) TOKEN_JSON without `JSON_UNESCAPED_SLASHES` | (a) line 125: -`'{"u":"a\/b",...` +`'{"u":"a/b",...`; (b) line 125: URL `https:\/\/cdn...` instead of `https://cdn...` | Hand on the input: untouched tokens (`a\/b`, `é`, `say \"hi\"`) stay byte-identical; changed tokens are written with slashes unescaped (so the signed text reads as the scrubbed URL). |
| 10 | raw_body scrubs ids used as object keys | COMPOUND: STRING_TOKEN gets `(?!\s*:)` (skip keys) and IG check disabled | line 130: -`'{"gen_FIXTURE_1":1}'` +`'{"gen_realGenA0001":1}'` | Hand: a key is a string token too; Spec §13.1 any real ID is replaced. With only the first edit the guard throws `...unrecognised identifier at list_page.raw_body.` (an uncaught exception from the production guard, not an assertion), so the compound form is the recorded one. |
| 11 | webhook fixtures are re-signed over the scrubbed original raw text | (a) sign the unscrubbed `$recording['raw_body']`; (b) timestamp 0; (c) keep original signature; (d) status dropped to null | (a) line 140: `Failed asserting that two arrays are equal.` -`'Pixelforge-Signature' => 't=1764201600,v1=859aa774...` +`'...v1=8e6b1a9b...'`; (b) +`'t=0,v1=ee29227f...'`; (c) +`'t=1764201600,v1=deadbeef'`; (d) -`'status' => 200` +`'status' => null` | Spec §2.1 HMAC over `"<t>.<raw body>"`; Plan T3 re-signed with `whsec_test_fixture`; the signed text is the scrubbed raw body (hand: body in the fixture is what the receiving test re-verifies). Timestamp 1764201600 comes from the `RawRecording::webhook` input. `Content-Type: application/json`: see untraced U3. |
| 12 | webhook headers are an allowlist | (a) allowlist gains `pixelforge-account`; (b) `delivery-attempt` dropped; (c) allowlist off | line 157, `Failed asserting that two arrays are identical.` (a) +`5 => 'Pixelforge-Account'`; (b) -`3 => 'Pixelforge-Delivery-Attempt'`; (c) -`0 => 'Content-Type'...` | Spec §2.1 "Headers: `Pixelforge-Event-Id`..., `Pixelforge-Event-Type`, `Pixelforge-Delivery-Attempt`, and `Pixelforge-Signature`". Host, User-Agent, Cf-Connecting-Ip, X-Forwarded-For and Pixelforge-Account are account/owner identifying (Spec §13.1). Original key case kept (lowercase `pixelforge-event-type` retained): hand. `Content-Type` kept: U3. |
| 13 | webhook signature header is found whatever its case | COMPOUND: `strtolower($header) === ...` → `$header === 'Pixelforge-Signature'` and `$signed = false` → `true` | line 170: -`'t=42,v1=6b18b14b...'` +`'t=42,v1=00'` | Hand: HTTP header names are case-insensitive; expected = `hash_hmac('sha256','42.{"type":"ping"}','whsec_test_fixture')`. With only the first edit the run dies with an uncaught `RuntimeException: webhook_ping has no Pixelforge-Signature timestamp.` (recorded as the cause; the compound shows the assertion). |
| 14 | webhook without a signature timestamp is refused (`v1=00`, `t=,v1=00`, `x=1,t=abc`, `xt=5,v1=00`) | `$signed = false` → `true` kills all four (line 178, `Exception [RuntimeException] not thrown.`). Per-case: `t=,v1=00` killed by `(\d+)` → `(\d*)`; `x=1,t=abc` by `(\d+)` → `(\w+)`; `xt=5,v1=00` by removing `(?:^\|,)`; message text change kills all four (`Failed asserting that 'webhook_ping has no timestamp.' ... contains "webhook_ping has no Pixelforge-Signature timestamp."`) | line 178 | Spec §2.1 signature format `t=<unix>,v1=<hex>`: a header without `t=<digits>` as a whole part has no timestamp; hand on each input (empty digits, non-digits, `xt=5` is part `xt` not `t`). |
| 15 | webhook timestamp may follow other signature parts | COMPOUND: TS `(?:^\|,)t=` → `^t=` and `$signed = false` → `true` | line 185: -`'t=77,v1=e6936ef7...'` +`'v1=00,t=77'` | Spec §2.1 format only fixes the parts, not their order; hand: `t=77` after `v1=00` is still the timestamp. Expected = `hash_hmac('sha256','77.{"type":"ping"}',...)`. (Single-site break: uncaught `RuntimeException` ... no timestamp.) |
| 16 | webhook without any signature header is refused | (a) `$signed = false` → `true`; (b) `if ($webhook)` → `if (false)` | line 193 both: `Exception [RuntimeException] not thrown.` | Plan T3 "Webhooks are re-signed": a webhook recording with no signature cannot be re-signed, so refuse. Hand. |
| 17 | response fixtures keep allowlisted headers, decoded body and raw body, and drop the request | (a) allow `vary`; (b) allow `authorization`; (c) drop `retry-after`; (d) drop `idempotent-replayed`; (e) add `request` key; (f) body decoded as array | line 215, `Failed asserting that two arrays are equal.` (a) +`'Vary' => 'Accept, Origin'`; (b) +`'Authorization' => 'Bearer pf_fake_live_key_0000'`; (c) -`'Retry-After' => '5'`; (d) -`'Idempotent-Replayed' => 'true'`; (e) +`'request' => [...]`; (f) -`'body' => stdClass Object (...)` +`'body' => [...]` | Kept: Retry-After (Spec §2.1 "`429 rate_limit_exceeded` + `Retry-After`"), X-RateLimit-Limit/Remaining (Spec §2.1 "Every authenticated response carries..."), Idempotent-Replayed (Spec §2.1 "`Idempotent-Replayed: true`"). Dropped: Authorization/Set-Cookie/etc. (Spec §14.3 "API keys and `Authorization`... session cookies" removed). Request dropped: it carries the key and the idempotency key (Spec §13.1). IDs `gen_FIXTURE_1`, `{}` → empty object: hand. Content-Type: U3. |
| 18 | multi-value headers are joined | (a) `implode(', ', ...)` → `implode(',', ...)`; (b) first value only | line 232: `Failed asserting that two arrays are identical.` (a) -`'Content-Type' => 'application/json, charset=utf-8'` +`'...json,charset=utf-8'`; (b) +`'application/json'` | Hand: the RFC 9110 list form joins with `, `. Not in the spec or plan: UNTRACED beyond RFC convention (U4). |
| 19 | a body that is not json is kept as scrubbed text | (a) non-JSON `return $this->string($raw)` → `return $raw`; (b) body blanked | (a) COMPOUND with both guards disabled: line 238: -`'upstream busy gen_FIXTURE_1 see https://x.test/s'` +`'upstream busy gen_realGenA0001 see https://x.test/s?t=1'`; (b) line 238: -`'upstream busy gen_FIXTURE_1 see https://x.test/s'` +`''` | Spec §2.1 `503 overloaded` bodies are not guaranteed JSON; Spec §13.1 any real ID or URL must go. Expected text: hand (ID → placeholder 1, query dropped). Single-site (a) trips the guard with an uncaught `RuntimeException: ... URL query or fragment at create_503.body.` |
| 20 | only recorded fixture names are written, but every recording is scrubbed in the same pass | (a) write every recording (`if (true)`); (b) skip scrubbing unlisted names; (c) `ksort` removed | (a) line 250: `Failed asserting that two arrays are identical.` -`0 => 'create_202'` +`0 => 'aaa_extra_fail'...`; (b) line 251: -`'{"id":"gen_FIXTURE_2"}'` +`'{"id":"gen_FIXTURE_1"}'`; (c) line 251: -`FIXTURE_2` +`FIXTURE_3` | Plan T3 Interfaces list of fixture names (15 recordable + 4 hand-built); hand: sorted names `aaa_extra_fail` (id X → 1), `create_202` (id A → 2). |
| 21 | the guard refuses a url that keeps a query or fragment (escaped slashes, fragment) | (a) UG `[?\#]` → `[?]`; (b) UG without the optional-backslash parts; (c) guard disabled; (d) path joined with `/` instead of `.`; (e) message echoes the value | (a) fragment case, line 256: `Exception [RuntimeException] not thrown.`; (b), (c) both cases same message; (d) line 256: `Failed asserting that 'Scrubbed fixtures still contain a URL query or fragment at create_202/body/note.' ... contains "...at create_202.body.note."`; (e) line 256: `...note: https:\/\/x.test\/a?sig=LEAKSIG.' ... contains "...at create_202.body.note."` | Spec §13.1 "a check fails if any real ID or URL remains"; Spec §14.3 query/signature removed. Hand: JSON-escaped slashes (`\/`) survive the URL_TAIL scrub, so only the guard stops them; `LEAKSIG` must not appear in the message (secret hygiene). |
| 22 | the guard refuses a url query in a header | (a) `headers` key skipped in `guard()`; (b) UG disabled | line 272: `Exception [RuntimeException] not thrown.` | Spec §13.1 (any real URL anywhere); header path `create_429_rate.headers.Retry-After` is hand. |
| 23 | the guard refuses unrecognised identifiers (`key_AbCdEfGhIjKl`, `id is acct_0123456789ab.`, `zz_ABCDEFGHIJKLMNOP`) | (a) IG `{12,}` → `{13,}`; (b) IG `[a-z]{2,10}` → `[a-z]{3,10}`; (c) IG disabled; (d) message echoes value | (a) line 279: `Exception [RuntimeException] not thrown.` for `key_AbCdEfGhIjKl` and `id is acct_0123456789ab.`; (b) same for `zz_ABCDEFGHIJKLMNOP`; (c) all three; (d) line 279: `Failed asserting that 'Scrubbed fixtures still contain an unrecognised identifier at usage.body.account.key_id: key_AbCdEfGhIjKl.' ... contains "...at usage.body.account.key_id."` | Spec §13.1 "a check fails if any real ID ... remains" (account-identifying IDs other than gen/evt). Hand: `AbCdEfGhIjKl` and `0123456789ab` are exactly 12 chars; `zz` is a 2-letter prefix. The thresholds 12, 2 and 10 are design choices: U1. |
| 24 | the guard accepts placeholders and ordinary snake case words | (a) IG `{12,}` → `{11,}`; (b) gen/evt `{8,}` → `{7,}` in IG; (c) IG `[a-z]{2,10}_...{12,}` → `[a-z]{2,30}_...{8,}` | All three: `tests/passed 1/0`; the failure is an uncaught `RuntimeException` from the guard, because the test's only assertion is that the call does not throw: (a) `...unrecognised identifier at create_400_policy.body.error.x.` (`ab_ABCDEFGHIJK`, 11 chars); (b) `...at create_400_policy.body.error.id.` (`gen_FIXTURE`, 7 chars); (c) `...at create_400_policy.body.error.code.` | Hand: `content_policy_violation`, `concurrency_limit_exceeded`, `image_tokens_per_reference` are words of the Spec §2.1 contract and must not be flagged; `gen_FIXTURE_12` is a placeholder. See U1 for the thresholds. |
| 25 | the guard refuses environment values (key, key tail, secret, tunnel host, tunnel host without scheme) | (a) `str_contains` disabled; (b) tail `-8` → `-9`; (c) DEV_SECRET entry blanked; (d) tunnel host entry blanked; (e) scheme not added; (f) DEV_KEY entry blanked; (g) message echoes the secret | (a) line 298: `Exception [RuntimeException] not thrown.` for all 5 cases; (b) `key tail` only; (c) `secret` only; (d) `tunnel host` and `tunnel host without scheme`; (e) `tunnel host without scheme` only; (f) `key` case: `Failed asserting that 'Scrubbed fixtures still contain the last 8 characters of PIXELFORGE_DEV_KEY at usage.body.note.' ... contains "...contain PIXELFORGE_DEV_KEY at usage.body.note."`; (g) line 298 for all 5: `Failed asserting that 'Scrubbed fixtures still contain PIXELFORGE_DEV_KEY at usage.body.note: pf-fake-key-ABCD-1234-WXYZ.' ... contains "...usage.body.note."` | Plan T3 Step 3 and Spec §14.3 ("API keys... `whsec_` secrets" never stored) and Spec §13.1 (account-identifying values, owner tunnel host). Leak strings are the test's own inputs. `234-WXYZ` is the last 8 chars of `pf-fake-key-ABCD-1234-WXYZ` (hand count). The "last 8 characters" rule is a design choice: U2. |
| 26 | the guard checks environment values in headers too | `headers` key skipped in `guard()` | line 317: `Exception [RuntimeException] not thrown.` | Spec §13.1; same hand reasoning as #22. |
| 27 | empty or unset environment values match nothing (unset, empty, not strings, url without host) | (a) `array_filter` condition → `true`; (b) non-string value falls back to `'anything'`; (c) no-host fallback → `'anything'`; (d) empty key tail → `'anything'` | the failure is an uncaught `RuntimeException` from the guard (the test asserts `->toHaveKey('usage')`): (a) 4/4 cases: `...still contain PIXELFORGE_DEV_KEY at usage.body.note.`; (b) 3 of 4 cases (`unset`, `not strings`, `url without host`; `empty` passes because `''` is a string); (c) 4/4: `...the RECORD_TUNNEL_URL host at usage.body.note.`; (d) 4/4: `...the last 8 characters of PIXELFORGE_DEV_KEY at usage.body.note.` | Hand: an empty needle matches every string in `str_contains` (PHP 8), so unset values must be filtered out; the note `"anything at all"` is the probe. A matching fallback is a stand-in for any non-empty fallback. |
| 28 | the recorded fixture names | (a) drop `webhook_ping`; (b) add `create_401` | line 332: `Failed asserting that two arrays are identical.` (a) -`14 => 'webhook_ping'`; (b) shifts indexes 6-9 | Plan T3 Interfaces lists 19 names; the four it marks "hand-built from the §2.1 error shape... `"synthetic": true`" (`create_429_daily`, `create_401`, `create_409`, `create_422`) are not recordable, leaving the 15 in the test. Hand: 19 − 4 = 15. |
| 29 | run scrubs a raw directory into fixture files | (a) glob `*.json` → `*`; (b) PRETTY_PRINT removed; (c) trailing newline removed; (d) `wrote $name.json` → `wrote $name`; (e) missing list separator `, ` → `,`; (f) label `environment values checked:` → `checked:`; (g) exit 0 → 3 | line 350 (a) `Failed asserting that 1 is identical to 0.`; (g) `Failed asserting that 3 is identical to 0.`; line 352 (b), (c) `Failed asserting that two strings are identical.` -`'{ ⏎ "status": 202,...` / -`}' ⏎ -'` (newline); line 368 (d) -`'wrote create_202.json ⏎ wrote webhook_ping.json` +`wrote create_202...`; (e) -`missing: pricing, create_202_replayed,...` +`missing: pricing,create_202_replayed,...`; (f) -`environment values checked: PIXELFORGE_DEV_KEY, the last 8 characters of PIXELFORGE_DEV_KEY.` +`checked: ...` | Plan T3 Step 3: the scrubber runs over raw recordings and writes `tests/Fixtures/pixelforge/*.json`. The missing list = the 13 of 15 names not written (hand: 15 − create_202 − webhook_ping). Files in a subdirectory (`webhooks/`) and `notes.txt` ignored: hand (they are not `<name>.json` recordings). File formatting (pretty print, trailing newline, label text): design choice pinned by the test: U5. |
| 30 | run says when no environment values were checked | (a) `'none'` → `'nothing'`; (b) empty filter removed | line 385: `Failed asserting that 'wrote usage.json\n...' ends with "environment values checked: none.\n"` for (a); for (b) `Failed asserting that 'refusing: Scrubbed fixtures still contain PIXELFORGE_DEV_KEY at usage.raw_body.\n...'` | Hand: empty `PIXELFORGE_DEV_KEY` and an unrelated `PATH` mean no values are checked; the run must say so (Spec §13.1 transparency). Wording: design choice (U5). |
| 31 | run writes nothing when the guard trips | (a) refuse path `return 1` → `return 0`; (b) `refusing: ` prefix removed; (c) `mkdir($outDir)` moved before the guard | (a) line 396: `Failed asserting that 0 is identical to 1.`; (b) line 397: -`'refusing: Scrubbed fixtures still contain PIXELFORGE_DEV_SECRET at usage.body.note.` +`'Scrubbed fixtures...'`; (c) line 398: `Failed asserting that true is false.` | Spec §13.1 "a check fails if any real ID or URL remains": a tripped guard must stop the run and leave no fixture directory. The message path `usage.body.note` is hand. |
| 32 | run keeps slashes and unicode unescaped in fixture files | (a) FILE_JSON without `JSON_UNESCAPED_SLASHES`; (b) without `JSON_UNESCAPED_UNICODE` | line 409 both: `Failed asserting that '{\n ...' contains "\"u\": \"https://x.test/a\""` (a) / `"\"e\": \"é\""` (b) | Hand: fixtures committed to the repo must read like the original (and must not alter URL text). Design choice: U5. |
| 33 | run reports a complete set | (a) label `'none'` → `'zero'`; (b) skip the first fixture write | (a) line 423: `Failed asserting that 'wrote create_202.json\n...' contains "missing: none."`; (b) line 423: `Failed asserting that 16 is identical to 17.` | Hand: 15 fixtures + `.` and `..` = 17 directory entries (`scandir`). Plan T3 Interfaces (15 recordable names). |
| 34 | run refuses bad arguments (none, one, three, missing raw dir) | (a) `!== 2` → `< 2`; (b) `!== 2` → `> 2`; (c) `is_dir` check removed; (d) usage text changed; (e) exit 2 → 1 | (a) `three`: line 431: `Failed asserting that 0 is identical to 2.`; (c) `missing raw dir`: line 431: -`'usage: php scripts/scrub.php <raw-dir> <fixture-dir>` +`'refusing: the fixture directory is the raw directory`; (d), (e) all four cases: `Failed asserting that two strings are identical.` (-`'usage: ...` +`'usage: scrub`) / `Failed asserting that 1 is identical to 2.`; (b) kills `none` and `one` only through uncaught errors (`is_dir(): Argument #1 ($filename) must be of type string, null given`), not an assertion: the assertion kill for those two cases is (d) and (e) | Hand: the script takes exactly two arguments, the first an existing directory (`usage: php scripts/scrub.php <raw-dir> <fixture-dir>` appears in the Task 3 file list: `scripts/scrub.php` run by the owner). Exit code 2 for usage: design choice (U5). |
| 35 | run refuses to write fixtures into the raw directory | (a) `realpath($rawDir) === realpath($outDir)` → `$rawDir === $outDir`; (b) check disabled | line 446 both: `Failed asserting that 0 is identical to 2.` | Spec §13.1 / Plan T3: the raw recordings are secret (never committed); writing scrubbed output over them would destroy the evidence. Hand: `$raw` and `$raw.'/'` are the same directory but different strings. |
| 36 | run refuses raw files that are not recordings | (a) JSON-error `return 1` → `return 0`; (b) message changed | (a) line 457: `Failed asserting that 0 is identical to 1.`; (b) line 458: -`'refusing: create_202.json is not valid JSON.` +`'refusing: create_202.json is bad.` | Hand: `[1,2` is invalid JSON; the run must stop and write nothing (`is_dir($out)` false). |
| 37 | run creates a nested fixture directory | (a) `mkdir($outDir, recursive: true)` → `mkdir($outDir)`; (b) `mkdir` block removed | line 470 both: `Failed asserting that false is true.` | Plan T3 file list: fixtures live in `tests/Fixtures/pixelforge/`, a nested path. |
| 38 | a recording without a body keeps an empty body | `?? ''` → `?? 'x'` | line 479: `Failed asserting that two strings are identical.` -`''` +`'x'` | Hand: no `raw_body` means empty. |
| 39 | the key check uses exactly the last 8 characters | (a) tail `-8` → `-7`; (b) → `-6` | the failure is an uncaught `RuntimeException` from the guard (the test asserts `->toHaveKey('usage')`): `Scrubbed fixtures still contain the last 8 characters of PIXELFORGE_DEV_KEY at usage.body.note.` for both | Hand: the note contains `34-WXYZ` (7 chars), which must not match an 8-char tail (`234-WXYZ`); with a 7-char tail it matches. The lower bound is #25 `key tail`. Rule "8": U2. |

Note 1 (test 2): the key `gen_realid12345` is in an array key, not a value: `walk()` only rewrites string values, so the key survives and the GUARD (run on the whole JSON text) sees it.

## 3. Not failing / untraced

### Not failing

1. **EstimatorTest `rejects_negative_reference_count` (-1, -2).** Both datasets pass with the named check removed.
   - Break 1: Estimator:15 `if ($referenceCount < 0)` → `if (false)`. Output: `tests/passed: 2/2`.
   - Break 2: Estimator:15 → `if ($referenceCount < -1)`. Output: `tests/passed: 2/2`.
   - Cause: `CostCalculator::providerCost()` throws `InvalidArgumentException('Token counts cannot be negative.')` for the negative image-token count (765 × -1), so the test's expected exception comes from a second, downstream guard. The test therefore does not prove the Estimator's own check exists.
   - It does fail when both guards are removed together (COMPOUND: Estimator:15 `if (false)` and CostCalculator:14 `if (false)`): `Failed asserting that exception of type "InvalidArgumentException" is thrown.` for both datasets (line 113).
   - Per the method this is recorded as not failing. The controller should dispatch the rewrite (test first), for example by asserting on the exception message `Reference count cannot be negative.`.

### Untraced or weakly traced values (values only the implementation explains, or design constants with no source)

- **U1. Identifier guard thresholds** (tests 23, 24): `[a-z]{2,10}_[A-Za-z0-9]{12,}`. The spec and plan give only `/(gen|evt)_[A-Za-z0-9]{8,}/`. The boundary inputs `key_AbCdEfGhIjKl` (12), `ab_ABCDEFGHIJK` (11), prefix length 2 and the 10-char prefix limit are not in any source. Note also that, because the regex is unanchored, a prefix upper bound of 10 is not enforced by any test (a break to `{2,3}` still passed 3/3 on #23).
- **U2. "Last 8 characters of the key"** (tests 25 `key tail`, 39): spec and plan do not name this rule; they only require account-identifying values to be replaced and real IDs to fail the check.
- **U3. `Content-Type` is kept in the header allowlists** (tests 11, 12, 17): the spec lists no response header named `Content-Type`. The plan says only that a fixture holds `headers`.
- **U4. Multi-value header join `", "`** (test 18): RFC 9110 convention, not in spec or plan.
- **U5. Output wording and formats** (tests 29-34): the `wrote ...`, `missing: ...`, `environment values checked: ...`, `refusing: ...` and usage lines; pretty-print and trailing newline; exit codes 0/1/2; `raw_body` as an extra fixture field (Plan T3 lists only `status`, `headers`, `body`). The test and the implementation agree, but no source gives these values.
- Not recorded as a gap: `JSON_PRESERVE_ZERO_FRACTION` in FILE_JSON. Removing it did not fail test 29 (`tests/passed: 1/1`), because the test's `rate` is written as `12.5` either way; no test names this behaviour.

## 4. Counts

- Tests in scope: 61 (Money 22: CostCalculator 7, Decimal 3, Estimator 9, UsdFormatter 3; ScrubTest 39). Recorded with a behavioural failure: 60.
- Not failing: 1 (`rejects_negative_reference_count`).
- Untraced / weakly traced: 5 groups (U1 to U5), covering ScrubTest tests 11, 12, 17, 18, 23, 24, 25, 29-34 and 39 in part.
- Tests whose recorded failure is an uncaught exception from the guard under test rather than an assertion line (the test's assertion is "does not throw"): ScrubTest #24, #27, #39, and the single-site forms of #10, #13, #15, #19 (the compound forms give assertion lines).

## 5. Final state

`git status --porcelain` (after the last revert):

```

```

(empty)

`git log -1 --oneline`:

```
8a08550 base 716bcc226afe436281b7f3bb31495dcff480343f
```

(unchanged from the start of the session)

## Rewrite: `EstimatorTest::rejects_negative_reference_count`

Commit: f178bef `test(money): the estimator itself refuses a negative reference count` (tests/ only).

Diff:
```
 test('rejects_negative_reference_count', function (int $count) {
-    (new Estimator)->estimate('abcd', '1536x1024', 'high', $count, PricingBody::make(), BigDecimal::of('1.25'));
+    $body = PricingBody::make();
+    $body['image_tokens_per_reference'] = 0;
+
+    (new Estimator)->estimate('abcd', '1536x1024', 'high', $count, $body, BigDecimal::of('1.25'));
 })->with([-1, -2])->throws(InvalidArgumentException::class);
```

Trace: counts -1 and -2 are invalid input (spec §2.1 `reference_images` max 4, so a count is 0 to 4). With 0 image tokens per reference, -1 x 0 = 0 and -2 x 0 = 0 tokens (hand), so CostCalculator's negative-token guard cannot fire and only the Estimator's own check can throw `InvalidArgumentException`. No message asserted.

Against current code: `{"result":"passed","tests":2,"passed":2}`.

RED (Estimator.php `if ($referenceCount < 0)` -> `if (false)` only; reverted afterwards):
- data set "(-1)", line 113: `Failed asserting that exception of type "InvalidArgumentException" is thrown.`
- data set "(-2)", line 113: `Failed asserting that exception of type "InvalidArgumentException" is thrown.`
`git status --porcelain` after revert: ` M tests/Unit/Money/EstimatorTest.php` only.

Runs: `vendor/bin/pest tests/Unit/Money` -> `{"tool":"pest","result":"passed","tests":37,"passed":37,"assertions":44}`; `vendor/bin/pint --test tests/Unit/Money/EstimatorTest.php` -> `{"tool":"pint","result":"passed"}`.

After commit, `git status --porcelain` is empty. Section 3 "Not failing" item 1 is resolved by this rewrite.

---

# Appendix B: Task 5 (agent report, verbatim)

## Item 1b report: Task 5 (audit), retroactive RED on behaviour

Start: `git log -1 --oneline` = `f178bef test(money): the estimator itself refuses a negative reference count`. Nothing committed, no test file touched, every production edit reverted with `git checkout -- <file>` and `git status --porcelain` printed empty after every break.

Sources used: spec §14, §14.1, §14.2, §14.3 (`/spec/superpowers/specs/2026-11-26-pixelforge-studio-design.md` lines 702-727); plan Task 5 lines 254-258 (`/spec/superpowers/plans/2026-11-26-pixelforge-studio-phase-1.md`); F21.

Counts: 31 tests recorded (each failed on its named behaviour under at least one break), 0 not failing, 15 with at least one UNTRACED value (listed in section 3). One recorded test has a coverage gap (section 2).

Notation: "line N" is the failing line in the test file (or vendor line when the test hit a Postgres error). Breaks are `file:line, before -> after`.

## 1. Table

### CanonicalJsonTest (`app/Audit/CanonicalJson.php`)

| file | test | break | failing assertion | expected values -> source |
|---|---|---|---|---|
| tests/Unit/Audit/CanonicalJsonTest.php | sorts_keys_recursively_and_keeps_list_order | CanonicalJson.php:21 `ksort($sorted, SORT_STRING);` -> removed | line 11: `Failed asserting that two strings are identical.` actual `{"b":1,"a":{"z":[3,1,2],"y":{"k":"v","c":null}},"c":[]}` (also: list branch `else { rsort($sorted); }` gives `"z":[3,2,1]`; no recursion `array_map(self::sort(...), $value)` -> `$value` gives unsorted inner keys) | Plan line 257: "`canonical_json` = keys sorted recursively". Hand: a < b < c at the top; inside a: y < z; inside y: c < k; list `[3,1,2]` keeps order (sorting a list is not "sorting keys"); `[]` encodes as `[]`. |
| same | does_not_escape_slashes_or_unicode | CanonicalJson.php:9 `JSON_UNESCAPED_SLASHES \| ` -> removed; and ` \| JSON_UNESCAPED_UNICODE` -> removed | line 15: `-'{"n":"é☃","u":"https://x/y"}'` `+'{"n":"é☃","u":"https:\/\/x\/y"}'`; second break `+'{"n":"é☃","u":"https://x/y"}'` | Plan line 257: "`JSON_UNESCAPED_SLASHES\|JSON_UNESCAPED_UNICODE`". Key order n < u by hand. |
| same | sorts_lists_of_objects_inside_without_reordering_the_list | CanonicalJson.php:18 `array_map(self::sort(...), $value)` -> `$value`; and list branch `else { sort($sorted); }` | line 20: `+'[{"b":1,"a":2},{"d":1,"c":2}]'` (no recursion); `+'[{"c":2,"d":1},{"a":2,"b":1}]'` (list sorted) | Plan line 257 (keys sorted recursively). Hand: each object sorted, list order kept. |

### BindingSummaryTest (`app/Audit/BindingSummary.php`)

| file | test | break | failing assertion | expected values -> source |
|---|---|---|---|---|
| tests/Unit/Audit/BindingSummaryTest.php | summarises_bindings_without_values | BindingSummary.php:15 `strlen` -> `mb_strlen`; `hash('sha256'` -> `hash('md5'`; line 13 `array_values(` removed; line 16 `get_debug_type` -> `gettype`; `'length' => strlen($value), ` removed; added `'value' => $value` | line 8: `Failed asserting that two arrays are identical.` (`-'length' => 6` `+'length' => 5`; `-'sha256' => '3c48...'` `+'sha256' => 'be50e847...'`; `-0 => Array` `+'k' => Array`; `-'type' => 'int'` `+'type' => 'integer'`; `-'length' => 6` removed; `+'value' => 'héllo'`) | §14.1: "`db.*` (redacted parameters)" and "The operational tier logs their length and hash, never their text." Hand: `héllo` = h(1)+é(2)+l+l+o = 6 bytes; sha256 of the same string is computed in the test with `hash('sha256', 'héllo')`. UNTRACED: "length" as bytes (spec silent on bytes vs characters), the algorithm sha256 (spec says "hash"; sha256 is the chain's algorithm), and the non-string type names `int`/`null`/`bool`/`float`/`DateTimeImmutable` (spec silent; they are `get_debug_type()` output). |

### RedactorTest (`app/Audit/Redactor.php`), re-derived from §14.3 and plan line 258

| file | test | break | failing assertion | expected values -> source |
|---|---|---|---|---|
| tests/Unit/Audit/RedactorTest.php | removes_every_secret_key_at_any_depth | Redactor.php:63 removed `'two_factor_recovery_codes'`; removed `'authorization'`; renamed `'webhook_secret'`; line 18 `strtolower($key)` -> `$key`; line 31 recursion `return $this->redact($value);` -> `return $value;`; line 34 non-string `return $value;` -> `(string) $value` | line 17: `Failed asserting that two arrays are identical.` (`+'two_factor_recovery_codes' => 'sk_test_fake'`; `+'authorization' => 'sk_test_fake'`; `+'webhook_secret' => 'sk_test_fake'`; `+'API_KEY' ... +'TOKEN' ... +'APP_KEY' ...` for case; `+'Authorization' => 'Bearer sk_test_fake'` and `+'token' => 'x'` for depth; `-'count' => 3` `+'count' => '3'` for non-strings) | §14.3 "Removed entirely: API keys and `Authorization`, `whsec_` secrets, invite tokens, passwords, session cookies, 2FA secrets, `APP_KEY`". Same value as the test: `authorization`, `api_key`, `invite`, `token`, `password`, `two_factor_secret`, `app_key`, `secret` are in plan line 258 and map to §14.3 words; "at any depth", "case-insensitive" are plan line 258. Mapping from §14.3 words, not on the plan list (interpretation, not spec-named keys): `two_factor_recovery_codes` ("2FA secrets"), `remember_token` ("session cookies"), `password_confirmation`, `current_password` ("passwords"), `webhook_secret` ("`whsec_` secrets"). Non-secret values (`visible`, 3, true, 1.5, null, `ok`=1, `n`=2) are kept: hand (nothing in §14.3 covers them). |
| same | strips_signature_from_signed_image_url | Redactor.php:55 appended query; `$parts['scheme'].'://'` -> `'https://'`; line 40 `strtolower($key) === 'image_url'` -> `$key === 'image_url'`; -> `true`; added port; added user | line 27: `-'https://cdn.x/i/abc.png'` `+'https://cdn.x/i/abc.png?sig=1&exp=2'`; line 28: `-'http://cdn.y/a/b.png'` `+'https://cdn.y/a/b.png'` / `+'http://user:pw@cdn.y:8080/a/b.png?sig=9'` / `+'http://cdn.y:8080/a/b.png'` / `+'http://user@cdn.y/a/b.png'`; line 29: `-'https://cdn.x/i/abc.png?sig=1'` `+'https://cdn.x/i/abc.png'` | §14.3 "Signed image URLs: only the host and path, without the query or signature" and plan line 258 "scheme + host + path" (plan example `https://cdn.x/i/abc.png?sig=1&exp=2` -> `https://cdn.x/i/abc.png`). `image_url` -> `https://cdn.x/i/abc.png` traced. `http://cdn.y/a/b.png` (userinfo and port dropped): consistent with "only the host and path" (host has no port); the scheme is kept per the plan. **UNTRACED (plan-derived, diverges from §14.3 wording): `other` = `https://cdn.x/i/abc.png?sig=1`** is expected to keep its signature because the key is not `image_url`. §14.3 speaks of signed image URLs, not of a key name; its words give `https://cdn.x/i/abc.png`. The plan (line 258, "replaces any `image_url` value") gives the test's value. |
| same | image_url_without_a_parseable_host_is_replaced | Redactor.php:52 `return self::REPLACEMENT;` -> `return $url;`; guard `isset(scheme, host)` -> `true` | line 33: `-'image_url' => '[redacted]'` `+'image_url' => 'not a url?sig=1'`; with guard `true`: `+'image_url' => '://not a url'` | §14.3 "only the host and path": with no host nothing can be kept, so the value cannot be emitted. **UNTRACED: the literal `[redacted]`** (neither spec nor plan names the marker; §14.3 says "removed entirely", which would also be satisfied by dropping the key or an empty string). Gap, see section 2: removing only the scheme half or only the host half of the guard still passes. |
| same | removes_whsec_anywhere_in_strings | Redactor.php:38 whole `preg_replace` -> identity; regex -> plan regex `/whsec_[A-Za-z0-9]+/`; `\S+`; `\w+`; `[^\s]+`; dropped `;` from the class; dropped `\s` from the class; replacement `''`; line 31 recursion removed | line 46: `-'a' => '[redacted]'` `+'a' => 'whsec_test_fixture'` (identity); plan regex: `+'a' => '[redacted]_fixture'`, `+'f' => 'x=[redacted]+b/c=d_e;y'`, `+'g' => '"[redacted]-r",z'`; `\S+`: `+'f' => 'x=[redacted]'`; no `\s`: `+'b' => 'prefix [redacted]'`; `''`: `+'a' => ''`; no recursion: `+0 => 'signing whsec_test'` | §14.3 "`whsec_` secrets" "removed entirely". **`a` = `whsec_test_fixture` -> `[redacted]`: traced to §14.3** (the secret is the whole `whsec_test_fixture`; handoff line 56 names it a secret). Plan regex `[A-Za-z0-9]+` would leave `_fixture` in the output: this is the Task 5 "corrected from the regex" case and the correction follows §14.3. `b` (whitespace ends the secret), `c` (recursion, "anywhere"), `e` = 42 (not a string, nothing to redact): traced by hand/plan. **UNTRACED (regex-derived): `f` `x=whsec_a+b/c=d_e;y` -> `x=[redacted];y`** and **`g` `"whsec_q-r",z` -> `"[redacted]",z`**. §14.3 gives no character class and no end of secret: that `+ / = - _` belong to the secret and that `;`, `,`, `"` end it is the implementation's `[^\s"'`,;&]` set. §14.3-derived value: the whole secret is removed, its end is not defined; no spec value exists. **UNTRACED: the literal `[redacted]`** (as above). |
| same | removes_cookie_headers | Redactor.php:63 removed `'cookie'`; removed `'set-cookie'`; line 18 `strtolower` removed | line 57: `+'Cookie' => 'laravel_session=fake'`; `+'SET-COOKIE' => 'a=b'`; both for the case break | §14.3 "session cookies" removed entirely. Header names `cookie` and `set-cookie` are not on the plan list (plan line 258); mapping from the §14.3 words (interpretation). `ok` => 1 kept: hand. |
| same | image_url_without_a_path_keeps_only_scheme_and_host | Redactor.php:55 `($parts['path'] ?? '')` -> `?? '/'`; query appended | line 61: `-'image_url' => 'https://cdn.x'` `+'image_url' => 'https://cdn.x/'`; `+'image_url' => 'https://cdn.xsig=1'` | §14.3 "only the host and path" (an absent path gives host only) and plan line 258 "scheme + host + path". Hand: `https://cdn.x?sig=1` has host `cdn.x`, no path, query dropped -> `https://cdn.x`. |

### AuditChainTest (`app/Audit/AuditLog.php`, `ChainVerifier.php`, `OperationalLogger.php`, `AssignRequestId.php`, `AppServiceProvider.php`)

| file | test | break | failing assertion | expected values -> source |
|---|---|---|---|---|
| tests/Feature/Audit/AuditChainTest.php | chain_links_and_verifies | AuditLog.php:38 `$previous = ...orderByDesc('id')->value('hash') ?? GENESIS` -> `$previous = self::GENESIS_HASH;`; `orderByDesc` -> `orderBy`; GENESIS `'0000` -> `'1000`; ChainVerifier.php:31 `return null;` -> `return 1;`; ChainVerifier.php:28 `$expectedPrevious = $row->hash;` -> `AuditLog::GENESIS_HASH` | line 42: `-'4ede6ac4...'` `+'0000000000000000000000000000000000000000000000000000000000000000'` (rows[1] prev); line 43 (orderBy); line 41 (genesis); line 44: `Failed asserting that 1 is identical to 0.` (both verifier breaks) | §14.2 "each row stores `prev_hash`", "`audit:verify` checks it"; plan "3 appends -> `audit:verify` exits 0" and `audit:verify` "exits 0 when the chain is intact". `rows[1]->prev_hash == rows[0]->hash`: hand (chain definition). **UNTRACED: the first row's `prev_hash` = 64 zeros** (spec and plan define no genesis value). |
| same | hash_follows_the_spec_formula | AuditLog.php:59 `$previous.CanonicalJson` -> `CanonicalJson`; `$previous.'\|'.CanonicalJson`; `sha256` -> `sha3-256`; removed `'type'` from hashed row; `'generation_id' => null` in hashed row; added `'x' => 1`; TIME_FORMAT without `.u`; `$requestId = null` | line 56: `Failed asserting that two strings are identical.` (expected vs actual hash differ in each case; e.g. no previous: `-'ff0ba422...'` `+'fb057ad7...'`) | §14.2 "`hash = sha256(prev_hash ‖ canonical_json(row))`"; plan line 256 "`hash = sha256(prev_hash . canonical_json(['occurred_at','type','request_id','generation_id','payload']))`", line 257 keys sorted recursively. Hand: sorted key order `generation_id, occurred_at, payload, request_id, type`, payload `{"a":{"b":2,"z":1},"to":"queued"}`; `‖` = plain concatenation (no separator); first row's previous = 64 zeros (**UNTRACED genesis**, as above). **UNTRACED: the timestamp text format** `YYYY-MM-DDTHH:MM:SS.uuuuuu+00:00` (spec and plan name no format; the test encodes `TIME_FORMAT`). `req-1` and the generation UUID are test inputs echoed back. |
| same | appends_hold_the_chain_head_advisory_lock | AuditLog.php:14 `CHAIN_LOCK` `5_200_000_001` -> `5_200_000_002`; -> `5_200_000_000` (full output below); AuditLog.php:36 lock call removed; `[self::CHAIN_LOCK]` -> `[self::CHAIN_LOCK + 1]` | line 69: `Failed asserting that 5200000002 is identical to 5200000001.`; `Failed asserting that 5200000000 is identical to 5200000001.`; line 70: `Failed asserting that 0 is identical to 1.` (lock call removed, and lock key +1) | §14.2 "Appends take one chain-head lock"; plan line 254 "takes `pg_advisory_xact_lock(<AUDIT_CHAIN_LOCK>)`". **UNTRACED: the value 5200000001** (plan names the constant but gives no number). Hand: `5200000001 = 1*2^32 + 905032705`, so Postgres reports `classid = 1`, `objid = 905032705` (matches the query); that only restates the chosen constant. Held-in-session: `count = 1` for a lock that `pg_locks` shows granted to this backend: hand. See section 4 for the pasted ±1 output. Note: `pg_try_advisory_xact_lock` in place of the blocking call passes this test (uncontended) and fails `concurrent_appends_never_fork`. |
| same | detects_modified_row | ChainVerifier.php:24 `$row->hash !== $recomputed` -> `false`; line 21 `json_decode($row->payload, true)` -> `[]`; line 25 `return $row->id;` -> `$row->id + 1` | line 80: `Failed asserting that 0 is identical to 1.`; line 81: `Failed asserting that 'Audit chain broken at id 1.\n' contains "3"` ; `... 'Audit chain broken at id 4.\n' contains "3"` | Plan "update `payload` as `pf_owner` -> exits 1 with the row's id" (that is the id of the modified row, rows[2] = third of four); §14.2 "`audit:verify` checks it". Hand: only the third row's payload differs, so the first broken row is that one. |
| same | detects_deleted_row | ChainVerifier.php:24 `$row->prev_hash !== $expectedPrevious \|\| ` -> removed; line 25 `return $row->id + 1` | line 92: `Failed asserting that 0 is identical to 1.`; line 93: `Failed asserting that 'Audit chain broken at id 4.\n' contains "3"` | Plan "`detects_deleted_row`" (no values); §14.2 chain. Hand: deleting row 2 of 4 leaves row 3 whose `prev_hash` is row 2's hash, not row 1's, so the first broken id is rows[2]. |
| same | detects_reordered_rows | ChainVerifier.php:24 prev check removed; line 14 `orderBy('id')` -> `orderBy('occurred_at')`; line 25 `return $row->id + 1` | line 108: `Failed asserting that 0 is identical to 1.` (both); line 109: `Failed asserting that 3 is identical to 2.` | Plan "`detects_reordered_rows`". Hand: swapping the ids of rows 2 and 3 puts old row 3 (prev = row 2's hash) at row 2's position after row 1 (hash different), so the first broken id is rows[1]. Survivor (random): `orderBy('hash')` passed (order by a random hash can coincide). |
| same | detects_a_tampered_first_row_prev_hash | ChainVerifier.php:24 whole condition `$row->prev_hash !== $expectedPrevious \|\| $row->hash !== $recomputed` -> `false` | line 118: `Failed asserting that null is identical to 1.` | Hand: first row's `prev_hash` changed to 64 ones; first broken id = that row's id. **Gap (section 2): removing either check alone still passes**, because each detects the tamper. |
| same | redaction_happens_before_hash | AuditLog.php:39 redactor call removed; `$raw = $payload; $payload = redact(...)` with the hash taken over `$raw` | line 130: `Expecting '{"note": "whsec_test_fixture"…xp=2"}' not to contain 'sig='.`; line 133: `Failed asserting that two strings are identical.` (`-'1e5d3c75...'` `+'a466571e...'`) for hashing the unredacted payload | §14.3 "Applied **before** the row is hashed, so the chain never contains them"; plan "the stored payload contains no `sig=` and the hash matches the redacted payload". Hand: canonical payload `{"image_url":"https://cdn.x/i/abc.png","note":"[redacted]"}` (image_url -> scheme+host+path per §14.3/plan; `token` removed per plan list; `note` whsec secret replaced). **UNTRACED: the literal `[redacted]`** for `note`. |
| same | evidence_requires_open_transaction | AuditLog.php:25 `DB::transactionLevel() < 1` -> `< 0`; -> `false` | line 137: `Exception [LogicException] not thrown.` | Plan line 254 "It must be called inside the caller's transaction"; §14.1 "append-only, same transaction as the change". Counts 0/1/0 and the rollback expectation: hand (Postgres rollback). The rollback assertions pass for any implementation. |
| same | operational_line_is_redacted_json_with_request_id | OperationalLogger.php:18 `$line = $this->redactor->redact($fields)` -> `$fields`; line 21 `=` -> `??=`; line 21 removed; line 20 `$line['type'] = 'x'`; line 19 TIME_FORMAT -> `'Y-m-d\TH:i:sP'` | line 168: `Expecting […] not to have key 'token'.`; line 166: `-'req-9'` `+'spoofed'` (both request_id breaks); line 165: `-'budget.check'` `+'x'`; line 170: `Failed asserting that '2026-11-29T21:56:56+00:00' matches PCRE pattern "/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00$/".` | §14.1 operational tier (`budget.*`, stdout); plan line 259 "a JSON line ..., through the `Redactor`, with `request_id` taken from `Context`"; §14 "Correlation by request ID". Token and `whsec_` removed: §14.3 (`token` plan list). `n` = 3: hand. A caller-supplied `request_id` is overridden by Context: plan line 259 ("taken from `Context`"). **UNTRACED: the `ts` format** (6-digit microseconds, `+00:00`); spec and plan name no operational timestamp format. Survivor: dropping the JSON flags `JSON_UNESCAPED_SLASHES\|UNICODE` from the logger passes (not asserted). |
| same | request_id_is_correlated_across_http_job_and_sql | AssignRequestId.php:21 `Context::add` removed; line 24 header removed; line 28 path -> `fullUrl()`; -> `getRequestUri().'?x'`; line 26 `'http.request'` -> `'http.req'`; AppServiceProvider.php:46 SQL compaction removed; line 45 `'db.query'` -> `'db.q'` | line 189: `Failed asserting that null is identical to 'req-abc_123'.`; line 46: `Header [X-Request-Id] not present on response.`; line 199: `-'/_probe'` `+'http://localhost/_probe'`; line 199: `+'/_probe?x'`; line 197: `Failed asserting that actual size 0 matches expected size 1.`; line 194: `-'select 1 as probe_marker'` `+'select   1   as probe_marker'`; line 193: `actual size 0 matches expected size 1.` | §14 "Correlation by request ID (`X-Request-Id` if it matches `^[\w-]{1,64}$` ...), carried into jobs and SQL with `Context`"; §14.1 "`http.*` (the path only; no query string, no fragment ...)", "`db.*`"; F21 (Context to jobs, `DB::listen`). `req-abc_123` matches the regex: hand. SQL `select   1   as probe_marker` -> `select 1 as probe_marker`: plan line 276 "compacted SQL". Gaps (section 2): the job leg is vacuous under `QUEUE_CONNECTION=sync`; a query string is never sent, so `getRequestUri()` (which includes the query) passes. |
| same | invalid_request_ids_are_replaced_by_a_uuid (dataset `65 characters`, `with a space`, `with a dot`) | AssignRequestId.php:17 `{1,64}` -> `{1,65}` (65 chars); `[\w-]` -> `[\w. -]` (space and dot); `[\w-]` -> `[\w.-]` (dot); line 19 `(string) Str::uuid()` -> `'fixed'` (dot) | line 207: `Expecting 'aaaaaaaa…' not to be 'aaaaaaaa…'.` (65); `Expecting 'req abc' not to be 'req abc'.`; `Expecting 'req.abc' not to be 'req.abc'.` (both dot breaks); line 208: `Failed asserting that 'fixed' matches PCRE pattern "/^[0-9a-f]{8}-.../".` | §14 `^[\w-]{1,64}$`, "otherwise a UUID". Cases: 65 chars (>64), space, dot (not `\w` or `-`): hand from the regex. Survivor: removing the `D` modifier (a trailing newline) is not in any dataset case. |
| same | a_missing_request_id_gets_a_uuid_and_a_64_character_one_is_kept | AssignRequestId.php:17 `{1,64}` -> `{1,63}`; line 19 uuid -> `'fixed'`; line 18 `? $header` -> `? 'x'.$header`; `is_string($header) && preg_match` -> `false && preg_match` | line 222: `-'aaaa…(64)'` `+'a857363a-4621-48b7-a221-3c04f47a5f7c'` (63); line 221: `Failed asserting that 'fixed' matches PCRE pattern "/^[0-9a-f-]{36}$/".`; line 222: `+'xaaaa…'`; line 222: `+'e9506423-...'` | §14 `^[\w-]{1,64}$`: a 64-character id is accepted, a missing header gets a UUID (36 characters: hand, 8-4-4-4-12 plus 4 hyphens). |
| same | concurrent_appends_never_fork | AuditLog.php:36 lock call removed; `[self::CHAIN_LOCK + getmypid()]`; `pg_try_advisory_xact_lock(?)`; line 38 `->skip(1)` | line 249: `Failed asserting that two strings are identical.` (`-'5b90368c...'` `+'0000...0000'`) for each | §14.2 "Appends take one chain-head lock"; plan "8 processes x 25 appends -> 200 rows, one chain, verifies". Hand: 8 x 25 = 200; every `prev_hash` equals the previous row's hash; 200 distinct `prev_hash` values. |
| same | uppercase_generation_id_is_normalised_and_verifies | AuditLog.php:30 `$generationId = strtolower($generationId);` removed | line 260: `Failed asserting that 1 is identical to 0.` (verify exit). Line 259 (the stored id) still passes: the Postgres `uuid` type lowercases on output | Hand: lowercase of the input `0B6F2C52-...`. **UNTRACED: the behaviour is in neither spec §14 nor plan Task 5** (normalising and then verifying); the expected lowercase string is a hand calculation of `strtolower`. |
| same | invalid_generation_id_is_rejected | AuditLog.php:31 `! Str::isUuid(...)` -> `false`; line 32 `throw` removed; `! Str::isUuid` -> `! is_string` | line 264: `Failed asserting that an instance of class Illuminate\Database\QueryException is an instance of class InvalidArgumentException.` | **UNTRACED: spec and plan Task 5 do not specify rejecting an invalid generation id or its exception type** (hand: `generation_id` is a `uuid` column, so an invalid string is a Postgres error otherwise). |
| same | sql_log_never_contains_binding_values | AppServiceProvider.php:47 `BindingSummary::of($query->bindings)` -> `$query->bindings`; `[]`; BindingSummary.php:15 sha256 of `$value.'x'`; added `'v' => $value`; `is_string($value)` -> `is_string($value) && false`; AuditLog.php:48 `CanonicalJson::encode` -> `json_encode` | line 281: `Expecting '{"sql":"select pg_advisory_xa…:null}' not to contain 'a fox painting https://ref.example/p.png'.`; line 282: `Failed asserting that '{"sql":...' contains "..."` (hash missing, empty bindings, no string detail, escaped slashes) | §14.1 "Prompts and reference URLs appear only in the evidence tier. The operational tier logs their length and hash, never their text." and "`db.*` (redacted parameters)". Hand: the bound payload text is `{"prompt":"a fox painting https://ref.example/p.png"}` (canonical, unescaped slashes per plan line 257); its hash is asserted as `hash('sha256', ...)`. **UNTRACED (weak): the algorithm sha256 and the `length` in bytes** (spec says "length and hash"). |

### AppRoleGrantsTest (migrations)

| file | test | break | failing assertion | expected values -> source |
|---|---|---|---|---|
| tests/Feature/Audit/AppRoleGrantsTest.php | app_role_can_select_and_insert_audit_events | `2026_11_27_000100_create_audit_events_table.php:27` `GRANT SELECT, INSERT ON audit_events` -> `GRANT SELECT ON`; -> `GRANT INSERT ON`; line 28 sequence grant removed | line 608 (vendor): `SQLSTATE[42501]: Insufficient privilege: 7 ERROR:  permission denied for table audit_events (Connection: pf_app_probe ... SQL: insert into audit_events ...)`; line 447: `permission denied for table audit_events ... SQL: select count(*) as c from audit_events`; `permission denied for sequence audit_events_id_seq` | §14.2 "the app role can only `INSERT` and `SELECT` `audit_events`". Counts 1 then 2: hand (one seeded row, one inserted). |
| same | app_role_cannot_update_or_delete_audit_events (dataset `update`, `delete`) | line 27 `GRANT SELECT, INSERT ON audit_events` -> `GRANT SELECT, INSERT, UPDATE ON` (breaks `update` only); -> `GRANT SELECT, INSERT, DELETE ON` (breaks `delete` only); `GRANT ALL` (both) | line 35: `Exception [Illuminate\Database\QueryException] not thrown.` (each case; `update` grant passes the `delete` case and vice versa) | §14.2 "can only `INSERT` and `SELECT`"; plan line 274 "`UPDATE audit_events` and `DELETE FROM audit_events` each throw `SQLSTATE 42501`". 42501 = insufficient_privilege: Postgres documented code. Count stays 1: hand. |
| same | app_role_can_read_and_write_generations | `2026_11_28_000000_create_generations_table.php:77` `GRANT SELECT, INSERT, UPDATE, DELETE ON generations` -> without `UPDATE`; without `DELETE`; without `SELECT`; without `INSERT` | line 633 (vendor): `SQLSTATE[42501]: ... permission denied for table generations ... SQL: update "generations" set "status" = submitting ...`; `... SQL: delete from "generations" ...`; line 608: `... SQL: insert into "generations" ...` | **UNTRACED: spec and plan state no app-role grants for `generations`** (§14.2 covers only `audit_events`). The expectation (read, write, delete one row, `delete` returns 1, status `submitting`) is a design choice; hand: delete returns the number of rows deleted (1). |
| same | app_role_can_read_and_write_flags_but_not_delete | `2026_11_28_000100_create_app_flags_table.php:26` `GRANT SELECT, INSERT, UPDATE ON app_flags` -> `... UPDATE, DELETE`; -> `GRANT SELECT, INSERT`; -> `GRANT SELECT, UPDATE`; line 27 sequence grant removed | line 69: `Exception [Illuminate\Database\QueryException] not thrown.` (delete granted); line 633: `permission denied for table app_flags ... SQL: update "app_flags" ...`; line 447: `permission denied for table app_flags ... insert into "app_flags"`; `permission denied for sequence app_flags_id_seq` | Spec line 228 "`app_flags` ... A row is active while it isn't cleared and isn't expired. History goes to `audit_events`" and plan line 409 (columns incl. `cleared_by`) imply rows are cleared, not deleted. **UNTRACED: no sentence grants or forbids `DELETE`; "not delete" is a design choice** (the `cleared_by` = `system` value is a test input, columns per plan line 409). |

## 2. Not failing and gaps

Not failing: none. Every test failed on at least one break of its named behaviour, with an assertion line shown above (no class-not-found, TypeError, syntax or unrelated-guard failures were counted).

Breaks that were discarded (not counted): `DB::transactionLevel() < 2` and `hash('sha512')`/`'type'` removal from the insert array produced Postgres or no-assertion failures; I replaced them with the breaks listed.

Gaps found (the test still fails on a break of its behaviour, but a narrower break survives). These are recorded for the controller and are not fixed:
- detects_a_tampered_first_row_prev_hash: removing the `prev_hash !== $expectedPrevious` check alone passes; removing the `hash !== $recomputed` check alone passes; initialising `$expectedPrevious` from the first row passes; hashing with `GENESIS_HASH` instead of `$row->prev_hash` passes. Only removing both checks fails (line 118). The genesis anchor is not pinned by this test.
- image_url_without_a_parseable_host_is_replaced: guard `isset($parts['scheme'], $parts['host'])` -> `isset($parts['host'])` passes, and -> `isset($parts['scheme'])` passes. Only `true` (no guard) fails. Neither half is pinned.
- removes_whsec_anywhere_in_strings: removing `,` from the delimiter class passes (the `"` already ends `g`). `&`, `'` and the backtick are not exercised.
- request_id_is_correlated_across_http_job_and_sql: the job leg runs under `QUEUE_CONNECTION=sync` (phpunit.xml line 39), so `Context` is in the same process and nothing crosses a serialisation boundary; no production code exists to break for that leg beyond `Context::add`. The path assertion has no query string, so `$request->getRequestUri()` (which includes the query, against §14.1 "no query string") passes.
- invalid_request_ids_are_replaced_by_a_uuid: removing the `D` regex modifier passes (no trailing-newline case).
- uppercase_generation_id_is_normalised_and_verifies: the first assertion (stored id lowercase) passes without `strtolower` because Postgres lowercases `uuid`; only the verify assertion (line 260) catches it.
- evidence_requires_open_transaction: the rollback assertions are Postgres behaviour and pass for any implementation.
- detects_reordered_rows: `orderBy('hash')` survived once (order by a random hash can coincide with id order).

## 3. UNTRACED values (spec/plan/fact/hand calculation do not explain them)

Redactor re-derivation (the owner's specific ask), per expectation:
- removes_every_secret_key_at_any_depth: the 8 plan-list keys and case/depth: traced (plan line 258, §14.3). The 5 extra keys (`two_factor_recovery_codes`, `remember_token`, `password_confirmation`, `current_password`, `webhook_secret`) and `cookie`/`set-cookie` follow §14.3 category words but the key names are an interpretation. Same value as §14.3: yes.
- strips_signature `image_url`/`IMAGE_URL`: same value as §14.3. `other` keeping its signature: **UNTRACED (plan-derived; §14.3's words "Signed image URLs: only the host and path" give `https://cdn.x/i/abc.png`)**.
- image_url_without_a_parseable_host: **UNTRACED: `[redacted]` marker**.
- removes_whsec `a`, `b`, `c`, `e`: traced to §14.3 (whole secret removed; the marker literal `[redacted]` is UNTRACED, see below). `f`, `g`: **UNTRACED (regex-derived)**; §14.3 gives no secret character set and no end of secret, so there is no §14.3-derived value for where `x=whsec_a+b/c=d_e;y` ends.
- `[redacted]` literal is used by Redactor tests, `redaction_happens_before_hash` and the whsec case. §14.3 says "removed entirely", not "replaced by a marker".

Other UNTRACED values:
- AuditLog::CHAIN_LOCK = 5200000001 (and the `classid 1` / `objid 905032705` in the test): constant chosen by the implementer; plan names `<AUDIT_CHAIN_LOCK>` without a number.
- GENESIS_HASH = 64 zeros (chain_links_and_verifies, hash_follows_the_spec_formula, concurrent_appends_never_fork, redaction_happens_before_hash).
- Timestamp text format `Y-m-d\TH:i:s.uP` (hash_follows_the_spec_formula, operational_line ts regex).
- BindingSummary: length in bytes, sha256, type names (BindingSummaryTest, sql_log_never_contains_binding_values).
- uppercase_generation_id_is_normalised_and_verifies and invalid_generation_id_is_rejected: behaviour not specified.
- app_role_can_read_and_write_generations and app_role_can_read_and_write_flags_but_not_delete: grants not specified.

Tests with at least one UNTRACED value (15): removes_every_secret_key_at_any_depth (key names by interpretation), strips_signature_from_signed_image_url, image_url_without_a_parseable_host_is_replaced, removes_whsec_anywhere_in_strings, removes_cookie_headers (key names), summarises_bindings_without_values, chain_links_and_verifies, hash_follows_the_spec_formula, appends_hold_the_chain_head_advisory_lock, redaction_happens_before_hash, operational_line_is_redacted_json_with_request_id, uppercase_generation_id_is_normalised_and_verifies, invalid_generation_id_is_rejected, app_role_can_read_and_write_generations, app_role_can_read_and_write_flags_but_not_delete (plus sql_log_never_contains_binding_values, weak: sha256 and byte length, which makes 16 if counted strictly).

## 4. AuditLog::CHAIN_LOCK ±1, by hand, full output

Run: `vendor/bin/pest tests/Feature/Audit/AuditChainTest.php --filter='appends_hold_the_chain_head_advisory_lock'`.

`AuditLog.php:14` `public const CHAIN_LOCK = 5_200_000_002;` (grep confirmed the edit):
```
{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":1,"duration_ms":2725,"failed":1,"failures":[{"test":"P\\Tests\\Feature\\Audit\\AuditChainTest::__pest_evaluable_appends__hold__the__chain__head__advisory__lock","file":"/workspace/tests/Feature/Audit/AuditChainTest.php","line":69,"message":"Failed asserting that 5200000002 is identical to 5200000001."}]}
```
reverted; `git status --porcelain` printed nothing.

`AuditLog.php:14` `public const CHAIN_LOCK = 5_200_000_000;`:
```
{"tool":"pest","result":"failed","tests":1,"passed":0,"assertions":1,"duration_ms":2539,"failed":1,"failures":[{"test":"P\\Tests\\Feature\\Audit\\AuditChainTest::__pest_evaluable_appends__hold__the__chain__head__advisory__lock","file":"/workspace/tests/Feature/Audit/AuditChainTest.php","line":69,"message":"Failed asserting that 5200000000 is identical to 5200000001."}]}
```
reverted; `git status --porcelain` printed nothing.

Observation: both ±1 breaks fail on the constant-pinning assertion (line 69) before the `pg_locks` assertion (line 70) is reached, so they prove the constant is pinned, not that the lock is held. The lock behaviour itself is proven by the separate breaks: lock call removed -> line 70 `Failed asserting that 0 is identical to 1.`; lock key `CHAIN_LOCK + 1` (constant unchanged) -> line 70 `Failed asserting that 0 is identical to 1.`. The constant's value is UNTRACED (section 3).

## 5. Final state

`git status --porcelain` (after the last break and revert):
```

```
(empty)

`git log -1 --oneline`:
```
f178bef test(money): the estimator itself refuses a negative reference count
```
(unchanged from the start)

---

# Appendix C: Task 7 (agent report, verbatim)

## Item 1c report: Task 7 (client, budget, number-preserving JSON, pricing refresher)

Method: each break was one edit to production code (saved/restored; `git checkout -- <file>` after each, `git status --porcelain` empty after each). No test file changed. Failing lines are copied from pest output (the harness prints `Failed asserting ...` per test; long diffs are cut at the first line). Test file line numbers are in the "@" column. `$P` below = the production file named in the row.

Abbreviations: PC = app/Pixelforge/PixelforgeClient.php, RB = app/Pixelforge/RequestBudget.php, NPJ = app/Pixelforge/NumberPreservingJson.php, PR = app/Pixelforge/PricingRefresher.php. Spec = /spec/.../2026-11-26-pixelforge-studio-design.md.

Hand-calculation convention for RequestBudget: window = 60 000 ms (Spec §7 "rolling 60 s record"); wait = oldest_entry + 60 000 - now, rounded UP to whole seconds (the test names it; hand: 1001 ms -> 2 s, 400 ms -> 1 s).

## 1. Table

### tests/Unit/Pixelforge/ClassificationTest.php

| file | test (dataset case) | break (file:line, before -> after) | failing assertion (verbatim) | expected values -> source |
|---|---|---|---|---|
| ClassificationTest | synthetic_fixtures_map_to_their_kind (unauthorized) | PC classify(): `$status === 401` -> `$status === 4010` | @:30 `Failed asserting that two variables reference the same object.` (Expected `Unauthorized`, actual `Uncertain`) | 401 -> Unauthorized: plan Task 7 "`Unauthorized` (401)"; Spec §6.4 row `401`. status 401, limit 60, remaining 42, retryAfter null, replayed false: fixture create_401.json (`status`, `X-RateLimit-Limit` 60, `X-RateLimit-Remaining` 42, no Retry-After, no Idempotent-Replayed); 60 also Spec §2.1 "60 requests a minute" |
| ClassificationTest | synthetic_fixtures_map_to_their_kind (daily limit) | PC classify(): `$status === 429 && $code === 'daily_limit_exceeded'` -> `... === 'xdaily'` | @:30 `Failed asserting that two variables reference the same object.` (Expected `DailyLimit`, actual `TemporaryRefusal`) | 429 daily -> DailyLimit: plan "`DailyLimit` (429 daily)"; Spec §6.4 row `429 daily_limit_exceeded`. retryAfter 3600: create_429_daily.json `Retry-After: 3600` |
| ClassificationTest | same (validation failed / idempotency key reused) | PC: `$status === 409, $status === 422` -> `$status === 409` (then `=== 422`) | @:30 same assertion (Expected `SuspectedBug`, actual `Uncertain`), only the dropped dataset case fails | 409, 422 -> SuspectedBug: plan "`SuspectedBug` (409, 422)"; Spec §6.4 row `409`, `422`. Fixtures create_409.json / create_422.json |
| ClassificationTest | same (all four) | PC interpret(): retry-after arg -> `null` | @:32 `Failed asserting that null is identical to 3600.` | 3600: create_429_daily.json |
| ClassificationTest | same | PC interpret(): limit arg -> `null` | @:33 `Failed asserting that null is identical to 60.` | 60: fixtures `X-RateLimit-Limit` |
| ClassificationTest | same | PC interpret(): remaining arg -> limit header | @:34 `Failed asserting that 60 is identical to 42.` | 42: fixtures `X-RateLimit-Remaining` |
| ClassificationTest | same | PC interpret(): replayed -> `true \|\| strtolower(...)` | @:35 `Failed asserting that true is false.` | false: fixtures have no Idempotent-Replayed header (Spec §2.1 sends it only on a replay) |
| ClassificationTest | same | PC interpret(): `$status` -> `200` | @:31 `Failed asserting that 200 is identical to 401.` (also 409, 422, 429) | status = fixture `status` |
| ClassificationTest | connection_failures_and_timeouts_are_uncertain (connection refused, timeout) | PC send(): `ResponseKind::Uncertain, 0` -> `ResponseKind::TemporaryRefusal, 0` | @:49 `Failed asserting that two variables reference the same object.` (Expected `Uncertain`, actual `TemporaryRefusal`) | Uncertain: plan "`Uncertain` (timeout, connection error, 5xx other than 503)"; Spec §6.4 row "Network error or timeout" |
| ClassificationTest | same | PC: httpStatus `0` -> `599` | @:50 `Failed asserting that 599 is identical to 0.` | 0 = "no HTTP status": hand (no response exists; see UNTRACED note 3 on the literal 0) |
| ClassificationTest | same | PC: body `null` -> `[]` | @:51 `Failed asserting that an array is null.` | body null: plan `body: ?array`, no response body to decode |
| ClassificationTest | same | PC: retryAfter `null` -> `5` | @:52 `Failed asserting that 5 is null.` | no headers exist on a transport failure: hand |
| ClassificationTest | same | PC: replayed `false` -> `true` | @:53 `Failed asserting that true is false.` | hand: no response, so not a replay |

### tests/Feature/Pixelforge/PixelforgeClientTest.php

| file | test (dataset case) | break | failing assertion | expected values -> source |
|---|---|---|---|---|
| PixelforgeClientTest | create_sends_the_contract_request | PC create(): path `/v1/generations` -> `/v1/generation` | @:61 `Failed asserting that two strings are identical.` (expected `.../v1/generations`) | URL/POST: Spec §2.1 "`POST /v1/generations`" |
| | | PC send(): `$method === 'POST' ? post : get` -> always `get` | @:62 `Failed asserting that two strings are identical.` ('POST' vs 'GET') | Spec §2.1 |
| | | PC send(): `withToken($key)` -> `withToken($key.'x')` | @:63 `Failed asserting that two arrays are identical.` (`Bearer pf_test_fake_key`) | key = config `pixelforge.labels.dev.key` set in beforeEach; Spec §6.4 step 2 "the row's label key". The `Bearer ` scheme is UNTRACED (note 1) |
| | | PC: `Idempotency-Key` -> `'x'.$idempotencyKey` | @:64 `Failed asserting that two arrays are identical.` | Spec §6.4 step 2 "`Idempotency-Key = id`" |
| | | PC create(): `metadata.local_id` -> `'x'.id`; `quality` -> `'low'`; `size` -> `'1024x1024'`; `prompt` -> `'x'`; reference_images line removed | @:65 `Failed asserting that two arrays are identical.` (each of the five) | Spec §6.4 step 2 "`metadata.local_id = id`"; body fields Spec §2.1 (prompt, size `1536x1024`, quality `high`, `reference_images` URL list, `metadata`); values are the Generation row set in beforeEach |
| | | PC interpret(): `$method === 'POST' && $status === 202` -> `=== 200` | @:75 `Failed asserting that two variables reference the same object.` (Expected `Accepted`, actual `Uncertain`) | Spec §2.1 "Success: 202"; plan "`Accepted` (202)" |
| | | PC: body decode `NumberPreservingJson::decode` -> `json_decode(.., true)` | @:76 `Failed asserting that two arrays are identical.` (`'40.00'` vs float) | Spec §5.1 "no float anywhere"; literal `40.00` is in the test's own faked body |
| | | PC: remaining arg -> limit header | @:78 `Failed asserting that 60 is identical to 41.` | 41 = the `X-RateLimit-Remaining` header the test fakes |
| PixelforgeClientTest | create_omits_empty_reference_images | PC create(): `reference_images === [] ? [] :` -> `false ? [] :` (and a second: `=== null`) | @Factory.php:498 `An expected request was not recorded.` / `Failed asserting that false is true.` (assertSent callback false) | UNTRACED (note 2): spec/plan are silent on omitting an empty list |
| PixelforgeClientTest | idempotent_replay_is_flagged | PC: `strtolower(..) === 'true'` -> `=== 'false'`; also RECORDED_HEADERS `idempotent-replayed` renamed (two breaks) | @:96 `Failed asserting that false is true.` (both) | Spec §2.1 "`202`, `Idempotent-Replayed: true`" -> replayed true; Accepted per plan |
| PixelforgeClientTest | retry_after_and_status_classes (503 overloaded) | PC classify(): `429, 503` -> `429` only | @:104 `Failed asserting that two variables reference the same object.` (Expected `TemporaryRefusal`, actual `Uncertain`) | 503 -> TemporaryRefusal: plan "(503, 429 rate, 429 concurrency)"; Spec §6.4. Retry-After 7: the header value the case sends |
| | (429 rate, 429 concurrency) | PC: `429, 503` -> `503` only | @:104 same | plan/Spec §6.4 "`503`, `429` rate or concurrency"; 12 and 5: header values sent (Spec §2.1 `Retry-After: 5` for concurrency) |
| | (400 policy) | PC: `$status === 400` -> `=== 401` | @:104 (Expected `PolicyRefusal`, actual `Uncertain`) | plan "`PolicyRefusal` (400)"; Spec §6.4 row `400 content_policy_violation` |
| | (500 other, 502 other, 404 on create, unexpected 200 on create) | PC: `default => Uncertain` -> `TemporaryRefusal` | @:104 four cases fail (Expected `Uncertain`, actual `TemporaryRefusal`) | plan "`Uncertain` (... 5xx other than 503)". 404/200 on a create: the plan lists NotFound/Found for GET only; Uncertain for a POST is the residual default: hand/UNTRACED-lite (note 2) |
| | (404 on create) | PC: `GET && 404` -> `404` | @:104 (Expected `Uncertain`, actual `NotFound`) | plan "`NotFound` (GET 404)" |
| | (unexpected 200 on create) | PC: `GET && 200` -> `200` | @:104 (Expected `Uncertain`, actual `Found`) | plan "`Found` (GET 200)" |
| | (zero retry) | PC integer(): `min_range => 0` -> `1` | @:105 `Failed asserting that null is identical to 0.` | "0" parses to 0: hand |
| | (minus one retry, negative retry) | PC integer(): drop `min_range` | @:105 `Failed asserting that -1 is identical to null.` / `-5 ...` | null for negative: UNTRACED (note 2) |
| | (503 with an http-date retry) | PC integer(): `filter_var(...)` -> `(int) $value` | @:105 `Failed asserting that 0 is identical to null.` | null for an HTTP-date: UNTRACED (note 2) |
| PixelforgeClientTest | reads_use_the_label_key_and_reconcile_purpose | PC get(): GET path `/v1/generations/{id}` -> `/x{id}` ; list(): drop cursor; usage(): swap start/end; usage path `/v1/usages` | @:140 `Failed asserting that two arrays are identical.` (URL list) (four breaks) | `/v1/generations/{id}`, `/v1/generations?limit&cursor`, `/v1/usage`: Spec §2.1 (GET list `limit`, cursor; GET retrieve; GET usage). Query names `start`/`end` UNTRACED (note 2) |
| | | PC send(): `withToken` only for POST | @:135 `Failed asserting that two arrays are identical.` | Spec §6.4 "label key"; "Bearer" UNTRACED (note 1) |
| | | PC send(): GET -> `post` | @:134 `Failed asserting that two strings are identical.` ('GET' vs 'POST') | Spec §2.1 |
| | | PC get() default purpose `'reconcile'` -> `'submit'`; list() default -> `'submit'`; usage purpose `'usage'` -> `'submit'` | no assertion line: `ERROR ... PixelforgeClient.php:71 Request budget refused submit for label dev; available in 60s.` (BudgetRefused thrown by the budget, test recorded 4 remaining) | purposes: Spec §7 "at <= 5 remaining, only the reconciler, /v1/usage and the pause probe may call"; test records remaining 4 (hand: 4 <= 5) so only reconcile/usage may pass. Recorded as an exception-failure, not an assertion (see section 2) |
| PixelforgeClientTest | list_without_a_cursor_sends_only_the_limit | PC list(): `['limit' => 50]` | @Factory.php:498 `An expected request was not recorded.` | default limit 100: plan `list(string $label, int $limit = 100, ?string $cursor = null)`; Spec §2.1 "`limit` 1-100" |
| PixelforgeClientTest | get_404_is_not_found | PC classify(): GET 404 line removed / mapped to Found | @:158 `Failed asserting that two variables reference the same object.` (Expected `NotFound`, actual `Uncertain` / `Found`) | plan "`NotFound` (GET 404)" |
| PixelforgeClientTest | evidence_is_redacted_and_written_outside_the_http_call | PC authenticated(): `send` wrapped in `DB::transaction` | @:163 `Failed asserting that 1 is identical to 0.` (transactionLevel inside the HTTP call) | Spec §14.3/plan: "evidence rows `provider.request` and `provider.response`" written around the call; level 0 = not inside a long transaction: hand (a held transaction across a 10 s HTTP call is the thing the test names) |
| | | PC: request evidence disabled (`1 \|\| AuditLog::evidence(`) | @:164 `Failed asserting that 0 is identical to 1.` | one `provider.request` before the call: plan "`::record()` after it, and evidence rows `provider.request` and `provider.response`" |
| | | PC: request/response evidence generation id `$generationId` -> `null` | @:174 `Failed asserting that two arrays are identical.` (generation_id) (two breaks) | `generation_id` = the row id: Spec §4.3 (`generations.id` is the idempotency/local id) |
| | | PC response evidence: `kind` -> `'x'`; `status` -> `200`; headers -> extra; `body` -> `null` | @:195 `Failed asserting that two arrays are identical.` (four breaks) | `'accepted'` = ResponseKind value, 202 = fixture status, header 40 = test's own header, `[redacted]`/query stripped = Spec §14.3 (traced via Redactor item, not this one) |
| | | PC request evidence: `path`, `purpose` -> 'reconcile', `query` removed | @:181 `Failed asserting that two arrays are identical.` (three breaks) | `/v1/generations`, purpose `submit`, `[]` query: Spec §2.1, plan purposes |
| | | PC: add `'auth' => 'Bearer '.$key` (and `$key`) to request evidence | @:176 `Expecting '{"auth": "Bearer pf_test_fake…: 40}}' not to contain 'pf_test_fake_key'.` | Spec §14.3 secrets never stored |
| | | PC: add `cookie a=b` + `?sig=SECRETSIG` URL / `whsec_fakefake` body to evidence | @:195 (shape mismatch; the dump `not->toContain` lines 176-179 PASSED because Redactor removed them) | Spec §14.3 redaction: owned by the Redactor item, not this file |
| PixelforgeClientTest | transport_failure_still_leaves_request_and_response_evidence | PC: request evidence disabled | @:210 `Failed asserting that two arrays are identical.` | plan evidence rows |
| | | PC: response evidence skipped for Uncertain | @:210 same | plan: "evidence rows ... `provider.response`" |
| | | PC send() catch: replayed `false` -> `true`; kind -> TemporaryRefusal; status `0` -> `504` | @:211 `Failed asserting that two arrays are identical.` (three breaks) | `body null`, `headers {replayed:false}`, `kind uncertain`, `status 0`: as classification test above |
| PixelforgeClientTest | the_response_headers_feed_the_budget | PC: `$this->budget->record(...)` removed | @:220 `Failed asserting that true is false.` | headers limit 30, remaining 5 (test's own): Spec §7 "stricter of our rolling 60 s record and `X-RateLimit-Remaining`"; hand: remaining 5 <= 5 -> submit false (Spec §7 reserve), reconcile threshold 0 -> true |
| | | PC: remaining passed as `null` | @:220 same | same |
| | | PC: limit passed as `0` | @:221 `Failed asserting that false is true.` | same |
| PixelforgeClientTest | create_is_refused_without_a_call_when_the_budget_is_spent | PC: `if (! acquire)` -> `if (false)` | @:232 `Expected BudgetRefused.` | Spec §6.4 step 1 "Take a budget token ... if there's none"; budget remaining 5 -> submit refused (hand: 5 <= 5) |
| | | PC: BudgetRefused wait -> literal `1` | @:236 `Failed asserting that 1 is identical to 60.` | 60 s: hand, remaining 5 from header at 12:00:00Z, header window 60 s -> 60 (Spec §7 window) |
| | | PC: BudgetRefused purpose -> `'reconcile'` | @:235 `Failed asserting that two strings are identical.` ('submit') | create purpose submit: plan |
| PixelforgeClientTest | pricing_needs_no_key_budget_or_evidence | PC pricing(): routed through `authenticated('dev','probe',..)` | @:250 `Failed asserting that true is false.` (Authorization header sent) | plan "`pricing()` (no key, never budgeted)"; Spec §2.1 "`GET /v1/pricing`, no key" |
| | | PC pricing(): sends the key | @:250 same | same |
| | | PC pricing(): also calls `acquire` | @:256 `Failed asserting that 2 is identical to 0.` (Valkey keys exist) | Spec §7 "Not counted: GET /v1/pricing" |
| | | PC pricing(): writes a `provider.response` evidence row | @:257 `Failed asserting that 1 is identical to 0.` | plan: evidence for "every authenticated call" only |
| | | PC pricing(): URL `/v1/prices`; records into budget | @:249 URL mismatch; @:256 `Failed asserting that 1 is identical to 0.` | Spec §2.1 |
| PixelforgeClientTest | list_evidence_records_the_query | PC: `'query' => []`; purpose -> `'usage'`; `'body' => []`; cursor -> `'x'` | @:266 `Failed asserting that two arrays are identical.` / @:267 `Failed asserting that two strings are identical.` ('reconcile') / @:268 `Failed asserting that an array is null.` | query `['cursor'=>'cur_fake','limit'=>25]` = args passed in the test; purpose reconcile: plan; body null for GET |
| PixelforgeClientTest | a_missing_or_empty_key_is_refused_before_any_call (null, empty) | PC: `\|\| $key === ''` removed / `! is_string` removed / whole guard `false` | @:275 `Exception [RuntimeException] not thrown.` (empty only / null only / both) | Spec §6.4 "the row's label key"; no key -> must not call (hand) |
| PixelforgeClientTest | a_trailing_slash_on_the_base_url_is_ignored | PC: `rtrim(base_url, '/')` removed; also extra `/` appended | @Factory.php:498 `An expected request was not recorded.` (both) | hand: base `https://pixelforge.example.test/` + `/v1/pricing` must not give `//v1/pricing` |
| PixelforgeClientTest | response_evidence_records_every_budget_header | PC: drop `retry_after`; drop `ratelimit_limit`; remaining -> limit; replayed -> `true`; `kind` -> `'uncertain'` | @:294 `Failed asserting that two arrays are identical.` (four) ; @:295 `Failed asserting that two strings are identical.` ('temporary_refusal') | 7, 30, 4: the test's own headers; Spec §7 uses these three headers; `temporary_refusal` = 503 per plan |

### tests/Feature/Pixelforge/RequestBudgetTest.php

| file | test | break | failing assertion | expected values -> source |
|---|---|---|---|---|
| RequestBudgetTest | stricter_of_two_counts | RB Lua: drop `if adjusted < remaining then ... end` | @:41 `Failed asserting that true is false.` | hand: 50 own calls (cap 60 -> own remaining 10), header 3 -> 3 usable (reconcile 3x, 4th false; submit false, 3 <= 5). Spec §7 "the stricter of our rolling 60 s record and X-RateLimit-Remaining" |
| | | RB Lua: `adjusted < remaining` -> `adjusted > remaining` | @:27 `Failed asserting that false is true.` (in the `take` helper) | same |
| | | RB Lua: drop `- since` from adjusted | @:43 `Failed asserting that true is false.` | hand: after 3 acquires header-adjusted = 3-3 = 0 -> 4th refused |
| | | RB Lua: header branch `if false then` | @:41 `Failed asserting that true is false.` | same |
| | | RB record(): drop `since = 0` reset | @:41 `Failed asserting that true is false.` | same |
| RequestBudgetTest | reserve_admits_only_reconcile_usage_probe | RB PURPOSES: `submit 5` -> 4 / 6; `image 10` -> 9 / 11; `reconcile 0` -> 1; `usage 0` -> 5; `probe 0` -> 5; ACQUIRE `>` -> `>=` | @:54 `true is false`, @:27 `false is true`, @:52 `true is false`, @:51 `false is true`, @:57 `false is true` (x3), @:52 `true is false` respectively | hand: header 60, 49 reconcile -> 11 left; image (<=10 refused) allowed once (Spec §7 "refused whenever <= 10 remain"); then 10 left, 5 submits (down to 5, Spec §7 "<= 5 only reconciler, usage, probe"), 6th submit/image false; 5 reserve calls true -> 0; then all false ("At 0") |
| RequestBudgetTest | blocks_at_zero_until_window_passes | RB ACQUIRE: `>` -> `>=` | @:68 `Failed asserting that true is false.` | 60 acquires used the whole cap (header 60); Spec §7 "At 0: wait for the window" |
| | | RB AVAILABILITY: `return wait` -> `wait + 1000` | @:69 `Failed asserting that 61 is identical to 60.` | hand: 60 000 ms /1000 = 60 s |
| | | RB: remove `ZREMRANGEBYSCORE` | @:77 `Failed asserting that false is true.` | hand: at 12:01:01 the entries (12:00:00) are 61 s old -> expired (Spec §7 "rolling 60 s") |
| | | RB: header expiry `< 60000` -> `< 600000` | @:77 same | same |
| | | RB: own wait `+ 60000` -> `+ 120000`; header wait `+ 120000` | @:69 `Failed asserting that 120 is identical to 60.` (both) | 60 s; 1 s at 12:00:59: hand 60 000 - 59 000 = 1 000 ms |
| RequestBudgetTest | waiting_time_rounds_up_to_whole_seconds | RB: `intdiv($waitMs + 999, 1000)` -> `intdiv($waitMs, 1000)`, and `+ 500` | @:85 `Failed asserting that 1 is identical to 2.` (both) | hand: at 12:00:58.999 the wait is 60 000 - 58 999 = 1 001 ms -> 2 s; at 12:00:59.600: 400 ms -> 1 s |
| RequestBudgetTest | reserve_refusals_report_the_wait_for_the_purpose_threshold | RB Lua: `index = count - cap + threshold` -> `count - cap` | @:98 `Failed asserting that 60 is identical to 50.` | hand: 30 at t0, 25 at t+10 s = count 55, submit threshold 5 -> the entry that must expire is index 55-60+5 = 0 (t0): wait 60 - 10 = 50 s |
| | | RB secondsUntilAvailable: threshold forced `0` | @:98 `Failed asserting that 0 is identical to 50.` | same |
| | | RB: null-purpose threshold `0` -> `5` | @:99 `Failed asserting that 50 is identical to 0.` | hand: without a purpose, remaining 5 > 0 -> 0 |
| RequestBudgetTest | image_refusals_wait_for_the_entry_that_frees_the_reserve | RB Lua: `index` -> `0`; `count - cap`; `count - cap + 5` | @:116 `Failed asserting that 50 is identical to 55.` / `60 ...` / `60 ...` | hand: entries 1 at t0, 1 at t5, 49 at t10 = 51; remaining 9 <= 10; index = 51-60+10 = 1 -> t5 entry; wait = 5+60-10 = 55 s; submit (threshold 5): 9 > 5 -> 0 |
| RequestBudgetTest | without_a_purpose_one_remaining_call_means_available_now | RB: null-purpose threshold `0` -> `5`; -> `1` | @:124 `Failed asserting that 60 is identical to 0.` (both) | hand: 59 of 60 used, remaining 1 > 0 -> 0 s |
| RequestBudgetTest | header_remaining_of_zero_waits_for_the_window | RB Lua: remove the header `wait` block | @:131 `Failed asserting that 0 is identical to 60.` | Spec §7 "At 0: wait for the window"; header 0 at 12:00:00 -> 60 s |
| | | RB: `adjusted < remaining and adjusted > 0` | @:130 `Failed asserting that true is false.` | acquire refused at 0 |
| | | RB: header expiry check removed | @:134 `Failed asserting that false is true.` | 12:01:01 header 61 s old -> allowed |
| | | RB: header wait `+ 30000` / `+ 120000` | @:131 `Failed asserting that 30 is identical to 60.` / `120 ...` | |
| | | RB record(): `remaining + 1`; `remaining_at + 60000` | @:130 `Failed asserting that true is false.` / @:131 `120 ...` | |
| RequestBudgetTest | retry_after_blocks_the_label_until_it_passes | RB record(): `retryAfter * 1000` -> `* 100` / no multiplier | @:141 `Failed asserting that 3 is identical to 30.` / `1 ...` | Spec §7 "wait for ... Retry-After"; 30 s header -> 30 s; hand: 29.980 s -> 20 ms -> 1 s |
| | | RB Lua: blocked check -> `if false`; `blocked` (no `> now`); `>= now+1500` | @:140 `true is false`; @:149 `false is true`; @:144 `true is false` | at 12:00:31 free (31 > 30) |
| | | RB Lua: `wait = max(wait, blocked - now)` -> `wait = 0` | @:141 `Failed asserting that 0 is identical to 30.` | |
| RequestBudgetTest | retry_after_on_503_blocks_too | RB record(): statuses `[429, 503]` -> `[429]` | @:155 `Failed asserting that true is false.` | Spec §6.4 row `503` "with Retry-After"; 20 s |
| RequestBudgetTest | retry_after_on_other_statuses_is_ignored | RB record(): statuses -> `[200, 429, 503]`; and condition dropped | @:162 `Failed asserting that false is true.` (both) | UNTRACED (note 2): Spec §7 mentions Retry-After only for 429/503 refusals; "ignored on 200" is a design choice |
| RequestBudgetTest | availability_waits_for_the_longer_of_window_and_retry_after | RB Lua: `max(wait, blocked-now)` -> `blocked - now` | @:179 `Failed asserting that 5 is identical to 10.` | hand: 60 calls at t0, at t50 own wait = 10 s; Retry-After 30 -> max = 30; second case Retry-After 5 -> max(10, 5) = 10 |
| | | RB: `-> wait` / `math.min` | @:171 `Failed asserting that 10 is identical to 30.` (both) | |
| RequestBudgetTest | adopts_header_limit | RB record(): no `limit` stored; Lua cap hard-coded 60; `max(limit,60)`; `if (false)` | @:27 `false is true` / @:187 `true is false` / @:187 / @:27 | Spec §7 "The limit comes from X-RateLimit-Limit"; plan "`X-RateLimit-Limit: 30` -> the cap becomes 30": 30 allowed, 31st false |
| RequestBudgetTest | missing_keys_start_with_allowance_of_ten | RB Lua: `or 10` -> `or 11` / `or 9` / `or 60` | @:194 `true is false` / @:27 `false is true` / @:193 `true is false` | Spec §7 "Keys missing: a starting allowance of 10"; plan "exactly 10 acquires succeed" |
| RequestBudgetTest | budgets_are_per_label | RB key(): label ignored (all parts) / only log shared / only state shared | @:27 `Failed asserting that false is true.` (all three) | Spec §7 "per label; each label is its own account" |
| RequestBudgetTest | unknown_purpose_is_rejected | RB threshold(): `?? throw` -> `?? 0`; -> throws RuntimeException | @:208 `Exception [InvalidArgumentException] not thrown.` / `Failed asserting that an instance of class Error ...InvalidArgumentException` | plan "`$purpose` in `submit\|reconcile\|usage\|probe`" (image added by the implementation; see note 4) |
| RequestBudgetTest | concurrent_acquires_never_exceed_the_allowance | RB: acquire made non-atomic (AVAILABILITY check in PHP, then unconditional ZADD) | @:238 `Failed asserting that 11 is identical to 10.` (run 1), `13 ...` (run 2) | 10 = Spec §7 starting allowance (flushdb, no keys); 2 runs |
| | | RB: ACQUIRE condition `if true` (always admit) | @:238 `Failed asserting that 240 is identical to 10.` | 12 workers x 20 = 240 |

### tests/Unit/Pixelforge/NumberPreservingJsonTest.php

| file | test | break | failing assertion | expected values -> source |
|---|---|---|---|---|
| NumberPreservingJsonTest | integers_stay_int_and_decimals_keep_their_literal | NPJ: drop exponent alternative `\|[eE][+-]?\d+` | @:10 `Failed asserting that two arrays are identical.` | Spec §5.1 "no float anywhere": `5.00` -> `'5.00'`, `-0.10` -> `'-0.10'`, `1e3` -> `'1e3'`, `2.5E-2` -> `'2.5E-2'`, `8.0` -> `'8.0'` (literal kept, hand); `12`, `7`, `0` stay int (not decimals) |
| | | NPJ: drop `-?` / make fraction optional / exponent sign dropped | @:10 `Failed asserting that null is identical to Array ...` / `two arrays are identical` | same |
| | | NPJ: callback trims zeros | @:10 `Failed asserting that two arrays are identical.` | same |
| NumberPreservingJsonTest | numbers_inside_strings_are_untouched | NPJ: remove `"..."(*SKIP)(*FAIL)` string alternative / weaken it / `(*SKIP)(*FAIL)` -> alternation | @:18 `Failed asserting that null is identical to Array ...` (three breaks) | hand: the string `"cost 5.00 \" 1.5e3 \\"` and `"1.50"` must round-trip as text; Spec §5.1 only converts numbers |
| NumberPreservingJsonTest | integers_beyond_php_int_become_strings | NPJ: drop `JSON_BIGINT_AS_STRING` | @:22 `Failed asserting that two arrays are identical.` | Spec §5.1 no float: 30-digit integer exceeds PHP_INT_MAX (hand: 9.22e18 < 1.2e29) -> kept as the digit string |
| NumberPreservingJsonTest | invalid_or_non_object_json_gives_null | NPJ: catch returns `[]` | @:26 `Failed asserting that an array is null.` | plan `body: ?array` (null = not a JSON object); hand: `{"a":` is invalid, `5.5`/`"x"` are scalars |
| | | NPJ: non-array -> `[]` ; `is_string -> (array)` | @:28 `Failed asserting that an array is null.` (both) | same |
| NumberPreservingJsonTest | nesting_is_accepted_to_depth_512_counting_the_innermost_level | NPJ: depth `512` -> `513` | @:34 `Failed asserting that an array is null.` | PHP `json_decode` depth semantics (php.net: depth = max nesting; check made with plain PHP `json_decode(str_repeat('[',N).str_repeat(']',N), true, 512)`: N=511 ok, N=512 "Maximum stack depth exceeded", N=513 error) |
| | | NPJ: depth `511` / `510` | @:33 `Expecting null not to be null .` (both) | 511 accepted |

### tests/Feature/Pixelforge/PricingRefresherTest.php

| file | test | break | failing assertion | expected values -> source |
|---|---|---|---|---|
| PricingRefresherTest | refresh_stores_a_snapshot_keeping_decimal_literals | PR: `fetched_at` `->subHour()` / `->addMinute()` | @:26 `Failed asserting that 3600.973038 is less than 5.` / `59.400432 is less than 5.` | Spec §4.3 `pricing_snapshots`: `fetched_at`, `body`; hand: fetched "now" (< 5 s) |
| | | PR: body -> only `rates` | ERROR `Undefined array key "characters_per_text_token"` (@HandleExceptions.php:267; not an assertion) | |
| | | PC (client decode): `NumberPreservingJson::decode` -> `json_decode(.., true)` | @:22 `Failed asserting that 5 is identical to '5.00'.` | Spec §2.1 pricing 5.00 / 40.00 (input text 5.00, output 40.00); `characters_per_text_token = 4` (Spec §2.1) -> int 4; `text_token_variance = 0.15` -> `'0.15'` (Spec §5.1 no floats; plan OQ-B2 "must arrive through NumberPreservingJson") |
| | | PR: `create` -> `firstOrNew` (nothing stored) | ERROR `No query results for model [App\Pricing\PricingSnapshot].` (not an assertion) | |
| PricingRefresherTest | a_failed_fetch_stores_nothing_and_fails_loudly | PR: failure guard disabled (`if (false)`); `throw` -> `return`; `kind` check dropped | @:32 `Exception [RuntimeException] not thrown.` (three) | plan: "inserts a pricing_snapshots row" only on a fetch; the throw is UNTRACED (note 2) |
| | | PR: a snapshot row inserted before the throw | @:33 `Failed asserting that 1 is identical to 0.` | stores nothing: plan |

## 2. Not failing / untraced

No whole test was left unfailing. Gaps found inside tests (breaks I tried that did NOT fail the named test; each is a behaviour the test's name or the plan/spec implies):

A. PixelforgeClientTest::the_response_headers_feed_the_budget (and the whole file `PixelforgeClientTest`, 28 cases):
   - `Retry-After` is not passed from the client to the budget: break `record($label, new ProviderResponse(..., null /*retryAfter*/, ...))` -> file result `passed tests=28 passed=28`. No client test checks that a 429/503 `Retry-After` blocks the label. (RequestBudgetTest covers `record()` itself only.)
   - `X-RateLimit-Limit` set to `null` in the client's `record()` call -> whole file `passed 28`. Setting it to `0` fails (@:221), so the limit is only caught through the cap-0 effect.
B. PixelforgeClientTest (create): the 10 s timeout (Spec §6.4 step 2, plan "with a 10 s timeout"): `TIMEOUT_SECONDS = 10` -> `30`, and -> `1`: whole file `passed=28`. Nothing asserts the timeout. (Http::fake exposes no timeout; needs an option capture.)
C. RequestBudgetTest::stricter_of_two_counts: ignoring our own count (`local count = 0`, and `local remaining = cap`) does not fail this test (header 3 is the stricter count in the test, so only the header side is shown). The own-count side is caught by other tests in the file (e.g. reserve_refusals..., image_refusals..., adopts_header_limit, missing_keys...): with `count = 0` the file gave `tests=17 passed=10`.
D. RequestBudgetTest::blocks_at_zero_until_window_passes: single breaks of the own-log window (`now - 30000`, `+ 30000` wait, `index = 0`) or of the header expiry/wait pass, because the header layer (60 -> 0 remaining) and the own log both block for the same 60 s; each masks the other. Combined or common-code breaks (`>=`, `wait + 1000`, window removal, expiry 10x) do fail it (recorded in the table).
E. PixelforgeClientTest::list_without_a_cursor...: `'cursor' => $cursor` (null) left in the query does not fail: Laravel drops null query values, an equivalent change.
F. NPJ::invalid_or_non_object_json_gives_null: the `if ($quoted === null) return null;` branch (regex failure) is never reached by any input of the test (break to `return []` -> passed). Defensive branch.
G. ClassificationTest vs plan Step 1: the plan lists each fixture file -> kind, plus `create_202_replayed.json` -> Accepted with replayed true. The test covers four fixtures only (401, 409, 422, 429 daily) and the two transport cases; 400, 429 concurrency, 503 and the replay fixture are covered by inline bodies in PixelforgeClientTest::retry_after_and_status_classes / idempotent_replay_is_flagged, not by fixtures.

UNTRACED values (no spec, plan or fact supports the literal; recorded for the controller; no change made):
1. `Authorization: Bearer <key>`: the scheme `Bearer` appears in no spec section, plan line or fact (grep over spec, plan, docs/facts.md: no hit). Tests: create_sends_the_contract_request, reads_use_the_label_key_and_reconcile_purpose. Needs a recorded call (OQ/recording) or the Pixelforge docs.
2. Design choices with no source:
   - PixelforgeClientTest::retry_after_and_status_classes: Retry-After `Wed, 21 Oct ...` -> null, `-1` -> null, `-5` -> null (spec says only "Respect the Retry-After header"; nothing about date or negative forms). The `'0'` -> 0 case is traced by hand.
   - PixelforgeClientTest::retry_after_and_status_classes: `404 on create` and `unexpected 200 on create` -> Uncertain (plan defines Found/NotFound only for GET; the POST residual is not stated).
   - PixelforgeClientTest::create_omits_empty_reference_images: omit `reference_images` when empty (Spec §2.1 lists the parameter; silent on empty).
   - PixelforgeClientTest::reads_use_...: usage query parameter names `start` / `end` (Spec §2.1 only says "Spans <= 92 days"; names appear only in the plan signature `usage(string $label, string $start, string $end)`).
   - RequestBudgetTest::retry_after_on_other_statuses_is_ignored: Retry-After on a 200 is ignored (spec does not say).
   - PricingRefresherTest::a_failed_fetch...: throwing a RuntimeException (vs. returning) is not in plan/spec; "stores nothing" is plan-traced.
3. The literal `httpStatus = 0` for a transport failure (plan `httpStatus` has no stated value for no-response). Hand reasoning only.
4. `image` purpose with threshold 10 (plan Task 7 lists `submit|reconcile|usage|probe`; Spec §7 supplies the image rule "refused whenever <= 10 remain"; the plan interface text omits `image`).

Exception-failure note: in `reads_use_the_label_key_and_reconcile_purpose` the purpose breaks fail with `BudgetRefused` ("Request budget refused submit for label dev; available in 60s.", PixelforgeClient.php:71), not an assertion line. It is a failure on the named behaviour (purpose) rather than a type/signature error, but it is listed here because it is not an `expect` failure. Likewise two PricingRefresher breaks end in an error (`Undefined array key`, `No query results`); each of those tests also failed on a true assertion in other breaks.

## 3. Final state

```
$ git status --porcelain
(empty)
$ git log -1 --oneline
574d8d3 fix(audit): redact query strings from every URL (§14.3)
```
(Same HEAD as at the start.) Baseline before breaks: `vendor/bin/pest tests/Unit/Pixelforge tests/Feature/Pixelforge` -> 58 passed.

---

# Appendix D: Task 8 and the traces (agent report, verbatim)

## Item 1d report: Task 8 (dispatcher, flags) + Trace A + Trace B

Start: `git log -1 --oneline` = `574d8d3 fix(audit): redact query strings from every URL (§14.3)`, `git status --porcelain` empty.
All breaks are single edits, each reverted with `git checkout -- <file>` and `git status --porcelain` printed empty after every run (shown as `STATUS:[]` in the run logs). Failing lines are verbatim from the pest JSON output (`message`), shortened only where a diff follows.
Files: D = `app/Generations/Dispatcher.php`, G = `app/Generations/Generation.php`, F = `app/Flags/AppFlags.php`; DT = `tests/Feature/Generations/DispatcherTest.php`, FT = `tests/Feature/Flags/AppFlagsTest.php`.
Spec = `/spec/superpowers/specs/2026-11-26-pixelforge-studio-design.md`, Plan = `/spec/superpowers/plans/2026-11-26-pixelforge-studio-phase-1.md` (Task 8, lines 402-430).

## 1. Table

### AppFlagsTest (4 tests)
| file | test | break (before → after) | failing assertion | expected values → source |
|---|---|---|---|---|
| FT | daily_block_expires_at_midnight_utc | F:62 `orWhere('expires_at', '>', $now)` → `'>='` | line 28: `Failed asserting that true is false.` (also: F:59 `where('key', $key)` → `'x'` gives line 21 `Failed asserting that false is true.`) | Now 2026-11-27T12:00Z; expiry 2026-11-28T00:00Z = "the next 00:00 UTC" (§6.6 Flags: "`daily_block` expires on its own at 00:00 UTC"). Active before expiry (§4.3 "active while it isn't cleared and isn't expired"); 23:59:59.999999 on 27th is before 00:00 on 28th by hand; at exactly 00:00:00 inactive: Plan l.409 "in the future" is strict, so equality is not future. `daily_block:test` never set → false (hand). |
| FT | a_flag_without_expiry_stays_active_until_cleared | F:62 `whereNull('expires_at')->orWhere` → `where('expires_at','<',$now)->orWhere` | line 37: `Failed asserting that false is true.` (also: F:60 delete `->whereNull('cleared_at')` gives line 40 `Failed asserting that true is false.`; F:45 `'cleared_by' => $actor` → `'x'` gives line 41 `Failed asserting that an object has a property 'cleared_by' with the value 'x'` with expected `'owner:1'`) | 2030 still active: Plan l.409 "`expires_at` is null or in the future" (null never expires). After `clear` inactive: "not cleared". `cleared_by` = the actor passed (`owner:1`, Plan l.409 column `cleared_by`, clear signature l.413). |
| FT | set_writes_evidence | F:30 `'flag.set'` → `'flag.sett'` | line 49: `Failed asserting that two strings are identical.` expected `'flag.set'` actual `'flag.sett'` (also: `'actor'`→`'x'` line 51 expected `'system'`; `'key'`→`'k'` line 52 expected `'daily_block:prod'`; expiry +1 day line 53 `Failed asserting that false is true.`) | type `flag.set`: Plan l.413 "Each writes evidence `flag.set` or `flag.clear`". actor `system` and key `daily_block:prod`: the arguments the test passes (Plan l.413 signature, l.415 key form `daily_block:<label>`). `expires_at`: the **current** value is an instant comparison `CarbonImmutable::parse($payload['expires_at'])->eq(parse('2026-11-28T00:00:00Z'))`, so the traced value is the instant passed to `set()` (28 Nov 00:00 UTC, as in test 1). It no longer depends on PostgreSQL's text rendering `'2026-11-28 00:00:00.000000+00:00'` (replaced in 22c0a1a). |
| FT | clear_writes_evidence | F:49 `'flag.clear'` → `'flag.clr'` | line 62: `Failed asserting that two arrays are identical.` `1 => 'flag.clear'` vs `'flag.clr'` (also: F:48 `if ($cleared > 0)` → `if (true)` line 65 `Failed asserting that 3 is identical to 2.`; `'actor' => $actor` → `'x'` line 67 expected `'owner:1'`; F:44 `'cleared_at'` → null line 65 `3 is identical to 2`) | order `['flag.set','flag.clear']`: Plan l.413 (set then clear). Second `clear` of an already-cleared key writes nothing, so count stays 2 and 1 row has `cleared_at`: hand reasoning from Plan l.409 ("Active means not cleared") plus l.413 (a clear that clears nothing is not an event). This one is an inference, not a quoted rule. Payload exactly `{actor: owner:1, key: paused:prod}`: the two clear arguments (Plan l.413). |

### DispatcherTest (13 tests)
| file | test | break (before → after) | failing assertion | expected values → source |
|---|---|---|---|---|
| DT | never_more_than_three_slots_per_label_under_concurrency (3 runs used) | D:105 `< self::SLOTS` → `<= self::SLOTS` | line 72: `Failed asserting that 4 is identical to 3.` Run 2, D:63 delete `$this->lock($label)` in `fill`: line 70 `Failed asserting that 3 is identical to 0.` (slotsWhileHeld; the workers did not wait on the held gate). Run 3, lock key `$label` → `'x'`: line 70 `3 is identical to 0.` | 10 pending, 6 workers, ≤3, exactly 3 jobs: Plan l.422 verbatim. 3 slots: §4.1 "The 3-slot gate, per label". Pending left = 10-3 = 7 (hand). Waiting = 6 = workers started (Plan "6 parallel"). Held gate means 0 slots while held: §6.3 "under a per-label advisory lock". classid 1100000100 in the wait query: see untraced. |
| DT | slot_gate_lock_does_not_share_the_chain_lock_space | D:100 `pg_advisory_xact_lock(?::int, hashtext(?))` → `pg_advisory_xact_lock(hashtext(?))` | line 89: `Failed asserting that 1 is identical to 2.` (objsubid). Other breaks: GATE_NAMESPACE +1 line 90 `Failed asserting that 1100000101 is identical to 1100000100.`; hashed key `$label` → `'x'` line 91 `Failed asserting that false is true.`; delete the lock in `grantResend` line 88 `actual size 0 matches expected size 1.` | `granted` false: 3 processing rows hold 3 slots (§4.1 SLOT, 3-slot gate) and the parked row is not in SLOT. One lock held (hand: one `grantResend` call, one label). `objsubid` 2 = PostgreSQL's two-int4 advisory form, as against 1 for the one-bigint form that AuditLog uses (PostgreSQL docs, pg_locks); that is the "different space" the name states. `is_label` = hand: pg_locks `objid` is the unsigned form of the int4 `hashtext('prod')`, i.e. `hashtext & 4294967295`. Spec §17 delegates "the advisory-lock key namespaces and hashing" to the plan. **UNTRACED values:** `1100000100` and `AuditLog::CHAIN_LOCK = 5200000001`, see section 2. |
| DT | fifo_order | D:70 `orderBy('created_at')` → `orderByDesc('created_at')` | line 105: `Failed asserting that two arrays are equal.` (3 ids expected vs 10:03/10:04 ids). Other breaks: `orderBy('id')` same line 105; SLOTS 4 line 103 `Failed asserting that 4 is identical to 3.` | Five rows created 10:03, 10:01, 10:04, 10:00, 10:02. Oldest three by hand = 10:00, 10:01, 10:02; 3 = cap. "oldest `pending` row": §6.3, Plan l.418 "(by `created_at`)". Queue `submissions`: Plan l.493 "on the queue `submissions`". |
| DT | parked_unconfirmed_does_not_hold_a_slot | G:154 `->whereNull('parked_at')` → `->whereNotNull('id')` | line 116: `Failed asserting that 0 is identical to 3.` (same line with the whole unconfirmed clause replaced by `Pending`) | 3 parked + 4 pending, one label: parked leave SLOT (§4.1 "`unconfirmed` that isn't parked"; §6.6 "frees its slot"), so 3 free slots, run grants 3, 1 pending remains (4-3, hand). |
| DT | an_unparked_unconfirmed_row_holds_a_slot | G:154 `->whereNull('parked_at')` → `->whereNotNull('parked_at')` | line 126: `Failed asserting that 2 is identical to 0.` (also: skip the unconfirmed clause `{ return;`: same line, `2 is identical to 0.`) | 3 unparked unconfirmed = 3 slots (§4.1 SLOT includes them), so 0 granted and nothing pushed. |
| DT | paused_or_blocked_label_dispatches_nothing (case `paused`, case `daily_block`) | `paused`: D:106 delete the `paused:` check. `daily_block`: D:107 delete the `daily_block:` check (so only `paused` remains) | `paused` case line 136: `Failed asserting that 3 is identical to 1.` `daily_block` case line 136: `Failed asserting that 3 is identical to 1.` (each case run alone, filter `paused_or_blocked.*paused` / `.*daily_block`) | 2 prod pending on a flagged label, 1 test pending: run grants 1 (the other label) §6.3 "the label isn't paused or blocked"; prod stays 2 pending, test 1 submitting, 1 job (hand). Flag expiry +1 h from now so it is active (Plan l.409). |
| DT | labels_are_independent | D:105 `where('api_key_label', $label)->slot()` → `Generation::query()->slot()` | line 148: `Failed asserting that 0 is identical to 3.` | 3 prod processing + 1 prod pending, 4 test pending: Plan l.426 "3 `prod` in flight do not block `test`". Granted 3 (test 3 of its 4), test slots 3, prod slots 3, prod pending 1 (hand). |
| DT | a_label_argument_limits_the_run | D:24 delete `->when($label !== null, ... where('api_key_label', $label))` | line 159: `Failed asserting that 2 is identical to 1.` (also: `$label` → `'$label'` literal gives `0 is identical to 1.`) | `run(?string $label = null)` (Plan l.416). With 'test': 1 granted; prod stays `pending` (hand). |
| DT | grant_resend_respects_gate | D:53 `\|\| ! $this->open($label)` removed | line 170: `Failed asserting that true is false.` Further: delete only the paused clause D:106: line 176 `Failed asserting that true is false.` T7 → T1 at D:57: line 181 `Failed asserting that false is true.`; drop the `SubmitGeneration::dispatch` line: line 186 `The expected [App\Jobs\SubmitGeneration] job was not pushed.` | Phase 1: 3 processing, parked row → false (§6.6 "a resend granted by the dispatcher's slot gate"; Plan l.419 "same gate"); status stays `unconfirmed`. Phase 2: 2 processing after one succeeds, but `paused:prod` active → false (§6.3). Phase 3: flag cleared → true, status `submitting`, `parked_at` still set and `uncertain_attempt` true: §6.6 "Sticky fields: `parked_at`, `unconfirmed_since` and `uncertain_attempt` survive T7". Job pushed (§6.3 after commit). Phase 4: 2 + 1 granted = 3 slots, the next parked row is refused (3-slot gate), exactly 1 job (hand). |
| DT | grant_resend_refuses_rows_that_are_not_parked_unconfirmed | D:50 delete `->whereNotNull('parked_at')` | line 199: `Failed asserting that true is false.` (live unconfirmed row). Unknown-id guard: D:41 `return false` → `return true` gives line 200 `Failed asserting that true is false.` Both status+parked clauses removed: line 199 | pending row → false and unparked unconfirmed → false: parked resends only (§4.1 "Parked: `unconfirmed` row with `parked_at`"; §6.6 "(parked) ... a resend granted by the dispatcher's slot gate"). Unknown uuid → false. Statuses stay `['pending','unconfirmed']` by `created_at` (hand), nothing pushed. Note: removing only the `status = unconfirmed` clause (D:49) does NOT fail the test (passed: 1 test, 5 assertions): TransitionService refuses T7 from `pending` (`wasIgnored`), so that clause is redundant and the `pending` case is covered by the transition table, not by the clause. The `parked_at` clause carries the test. |
| DT | no_job_is_queued_when_the_grant_rolls_back | D:93 `->afterCommit()` removed | line 237: `Failed asserting that 1 is identical to 0.` (Redis `queues:submissions` length). Second break, D:31 drop `DB::transaction` around `fill`: line 233 `Failed asserting that two arrays are identical.` `1 => 'pending'` vs `'submitting'` | Both rows `pending` after the second grant is refused by the trigger (all-or-nothing per label, Plan "T1 ... then dispatch afterCommit"; §6.3 "queue `SubmitGeneration` after commit"). 0 audit events, 0 jobs, transaction level 0: hand (rolled back). Exception `QueryException` containing the trigger's own text: the test defines the trigger (self-evident). |
| DT | a_run_holds_the_gate_of_each_label_it_fills | D:63 delete `$this->lock($label)` in `fill` | line 250: `Failed asserting that actual size 0 matches expected size 2.` | Two labels with a pending row, one `run`: two locks, `objsubid` [2,2] = the two-int form (see test 2). 2 = number of labels (hand). `classid 1100000100` in the query: see untraced. |
| DT | the_slot_cap_holds_when_run_and_grant_resend_race (3 runs used) | D:45 delete `$this->lock($label)` in `grantResend` | line 288: `Failed asserting that 4 is equal to 3 or is less than 3.` Same line for D:63 (lock removed from `fill`) and for `< self::SLOTS + 1` | 2 processing + 1 pending (the run) + 1 parked: the pending run takes the third slot, the resend must be refused: ≤3 and exactly 3 slots, 1 job (hand: 2+1 = 3, resend refused). §6.6 "granted by the dispatcher's slot gate" and §6.3 "under a per-label advisory lock". |

### Trace A row (TransitionTableTest, in the Task 6 file)
| file | test | break | failing assertion | expected value → source |
|---|---|---|---|---|
| `tests/Feature/Generations/TransitionTableTest.php` | sticky_fields_are_kept_by_every_other_transition, dataset `T10` | `app/Generations/TransitionService.php:79` `Transition::T10 => Status::Queued` → `Status::Processing` (T10 refused from `queued`) | line 523: `Failed asserting that true is identical to false.` | `wasIgnored` false: §4.1 T10 row, see Trace A. A second break (remove `Status::Processing` from T10's allowed targets, line 96) gives an exception `T10 cannot lead to processing.`, which does not count. |

## 2. Not failing / untraced
- **Not failing:** none. Every test failed on an assertion about its named behaviour. One finding inside a test: the `->where('status', Unconfirmed)` clause of `grantResend` (D:49) is redundant, see `grant_resend_refuses_rows_...`; the test still fails on the `parked_at` clause, so it is recorded, but a pending row with `parked_at` set is never exercised. Controller decision, not mine.
- **Untraced values (3 tests, one shared value):**
  1. `1100000100` (the gate's lock namespace; appears in `slot_gate_lock_does_not_share_the_chain_lock_space`, `a_run_holds_the_gate_of_each_label_it_fills` and the wait query of `never_more_than_three_slots_...`). Spec §17 says "the advisory-lock key namespaces and hashing" are settled in the plan; Plan Task 8 l.417 only says `pg_advisory_xact_lock(hashLabel($label))`. The number is an implementation choice the test pins. The invariant that the test names (a different lock space from the audit chain) is traced through `objsubid` 2 vs 1, not through the number.
  2. `AuditLog::CHAIN_LOCK = 5200000001` (`slot_gate_lock_...`, last line). Plan l.254 gives only `<AUDIT_CHAIN_LOCK>`. It belongs to the AuditLog item (INC-13 H3 row 6, `CHAIN_LOCK` ±1), not to this scope.
  No Dispatcher/AppFlags expectation depends on a value that only the implementation's output explains, apart from these two constants.

## 3. Trace A: Task 6 `wasIgnored` (T10 row)
Source: the Task 6 implementer transcript, `agent-ae8f1281d5445f414.jsonl`, entries [128]-[136].

- First GREEN attempt [129] (run 260 tests): 2 failures and 3 errors. Failure: `sticky_fields_are_kept_by_every_other_transition with data set "T10"`, `TransitionTableTest.php:502: Failed asserting that false is identical to true.`
- The edit [135] is a `php -r` `str_replace` on `tests/Feature/Generations/TransitionTableTest.php`. The agent's reasoning text [134]: "I'm correcting three mistakes in my own test expectations: the well-formed request count (27, since T12 is a request once and appears four times in the table), a wrong `wasIgnored` value for T10, and a malformed request that should have been a refused one."
- Before: the assertion was `expect($result->wasIgnored)->toBe($from === Status::Queued);` over the dataset rows
  - `'T10' => [Status::Queued, Transition::T10, Status::Processing, null, 'system'],`
  - `'refused T4' => [Status::Queued, Transition::T4, Status::Processing, null, 'system'],`
  so the test expected **both** queued rows to be ignored.
- After: the dataset gained a fifth column `bool $ignored`; `expect($result->wasIgnored)->toBe($ignored);` with
  - `'T9' => [..., 'owner:7', false]`, `'T10' => [Status::Queued, Transition::T10, Status::Processing, null, 'system', false]`, `'refused T4' => [Status::Queued, Transition::T4, Status::Processing, null, 'system', true]`.
  So the T10 row changed from "ignored" to "not ignored", and the T4-from-queued row stays ignored.
- The spec's T10 row (§4.1): "`| T10 | `queued` → `processing`/`succeeded`/`failed (provider code)` | Pixelforge reports it |`". T4's row: "`| T4 | `submitting` → `queued`/`processing`/... |`", so T4 applied to a `queued` row is not in the table, and §4.1 says "anything else is recorded as `ignored_stale`".
- **Verdict: the corrected expectation follows the spec's table, not the code.** `queued → processing` via T10 is an allowed transition, so `wasIgnored` is false; the old expectation (`$from === Status::Queued`) was the wrong one, and it was a test written from a rule of thumb. The same edit also changed the related `merge_never_nulls` case from T11 to T10 (T11 is `processing → ...`, so `queued → processing` is T10), which also follows §4.1.
- Current file check: the lines for the dataset and the assertion are identical in `git show 4ab0af5:tests/Feature/Generations/TransitionTableTest.php` and in HEAD (lines 510-528, verified by grep of both files).
- RED break: see the Trace A row above (`TransitionService.php:79`, line 523 failing: `Failed asserting that true is identical to false.`). Reverted, status empty.

## 4. Trace B: `NginxRoutingTest` (owner-run; nothing here was run by me)
Facts from the repo:
- `tests/Infra/NginxRoutingTest.php` (group `infra`) has 4 tests. The first, `webhook route is served by the webhook pool`, posts to `http://127.0.0.1:${PORT:-8080}/webhooks/pixelforge/dev` and expects the response header `X-Pool` to be `webhook`.
- `X-Pool` is set by `docker/php/pool-header.php` (`header('X-Pool: '.getenv('FPM_POOL'))`), loaded through `auto_prepend_file` in both pools; `docker/php/fpm-web.conf` sets `FPM_POOL = web`, `fpm-webhook.conf` sets `webhook`.
- `docker/nginx/app.conf` `location /webhooks/` ends with `fastcgi_pass php_webhook;` (the only `php_webhook` in that file). The file is copied into the image (`Dockerfile` line 41), so a rebuild is needed; `make test-infra` uses `compose run --build`, which rebuilds the image tagged `pixelforge-dev:local` by `compose.dev.yml` (the tag is named by compose; no separate `docker build` is needed).
- `make test-infra` starts the container `pixelforge-infra` (supervisord), sleeps 5 s, runs `vendor/bin/pest --group=infra $(PEST_FILTER)` inside, removes the container and exits with pest's status.

Commands (Git Bash, repo root; `git status --porcelain` must start empty):
```
git status --porcelain
docker rm -f pixelforge-infra 2>/dev/null

## 0. baseline, expect 4 passed
make test-infra

## 1. break: send the webhook location to the web pool (one line, one file: docker/nginx/app.conf)
sed -i 's/fastcgi_pass php_webhook;/fastcgi_pass php_web;/' docker/nginx/app.conf
git diff docker/nginx/app.conf
```
The diff must show exactly one changed line, in `location /webhooks/`: `-        fastcgi_pass php_webhook;` and `+        fastcgi_pass php_web;`.
```
## 2. run the infra suite on the broken config (rebuilds the image pixelforge-dev:local)
make test-infra
## or only the test that must fail (the quotes inside the single quotes are needed because the Makefile splits on spaces):
make test-infra FILTER='"webhook route is served by the webhook pool"'
```
Expected (predicted from the config; not yet seen): the build succeeds, the container starts, and `webhook route is served by the webhook pool` fails on its assertion, `Failed asserting that two strings are identical` with expected `'webhook'` and actual `'web'` (header `X-Pool` comes from the web pool, not a connection error). The other three tests are expected to pass, because they do not depend on the `/webhooks/` `fastcgi_pass` in `app.conf`: the 413 test (`client_max_body_size 256k` in the same location), the tunnel test (`tunnel.conf` still uses `php_webhook`), and the `/index.php/webhooks/...` test (a 404 `return` in nginx). So the expected summary is 1 failed, 3 passed, and `make` exits non-zero. If it fails with `cURL error 7` or a build error, the break did not reach the test and does not count as a RED.
```
## 3. restore and prove green
git checkout -- docker/nginx/app.conf
git status --porcelain
make test-infra
```
Expected: `git status --porcelain` prints nothing; `make test-infra` passes 4 tests. Paste the outputs of steps 0, 2 and 3 into the ledger.

## 5. Final state
`git status --porcelain` after the last break:
```

```
(empty)

`git log -1 --oneline`: `574d8d3 fix(audit): redact query strings from every URL (§14.3)` (unchanged).

---

# Appendix E: independent reproduction

## Item 1 verification (retroactive RED reproduced)

Row numbering: data rows of each report in document order across its tables (header and separator rows excluded). Rows 1, 4, 9, 15. No sampled row was a multi-process concurrency test. Line numbers in the "break" column of the reports had drifted from the current source, so each break was applied by its text, not by line number.

| report | row (test) | break | recorded line | your line | result |
|---|---|---|---|---|---|
| 1a | 1 docs_worst_case_vector | CostCalculator `dividedByExact(1_000_000)` -> `100_000` | 37 `Failed asserting that false is true.` | 37 same message | MATCH |
| 1a | 4 zero_usage_costs_zero | `->plus(1)->dividedByExact(1_000_000)` | 62 same | 62 same | MATCH |
| 1a | 9 passes_big_decimals_through | Decimal `return $value;` -> `BigDecimal::of((string) $value)` | 17 `two variables reference the same object` | 17 same | MATCH |
| 1a | 15 docs_example_maximum | Estimator max bound `plus` -> `minus` variance | 12 `false is true` | 12 same | MATCH |
| 1b | 1 sorts_keys_recursively_and_keeps_list_order | CanonicalJson remove `ksort` | 11 `two strings are identical` | 11 same | MATCH |
| 1b | 4 summarises_bindings_without_values | BindingSummary `strlen` -> `mb_strlen` | 8 `two arrays identical`, length 6 vs 5 | 8 same, `-'length' => 6 +'length' => 5` | MATCH |
| 1b | 9 removes_cookie_headers | Redactor remove `'cookie'` | 57 `+'Cookie' => 'laravel_session=fake'` | 58 same message and diff | MISMATCH (line only, off by 1; assertion is on line 58 of the current test file) |
| 1b | 15 detects_deleted_row | ChainVerifier remove `prev_hash !== $expectedPrevious \|\|` | 92 `0 is identical to 1` | 92 same | MATCH |
| 1b | CHAIN_LOCK +1 appends_hold_the_chain_head_advisory_lock | `CHAIN_LOCK = 5_200_000_002` | 69 `5200000002 is identical to 5200000001` | 69 same | MATCH |
| 1c | 1 synthetic_fixtures_map_to_their_kind (unauthorized) | `$status === 401` -> `4010` | 30 Expected Unauthorized, actual Uncertain | 30 same | MATCH |
| 1c | 4 synthetic_fixtures_map_to_their_kind (retry-after -> null) | retry-after arg `null` | 32 `null is identical to 3600` | 32 same (daily limit case) | MATCH |
| 1c | 9 connection_failures_and_timeouts_are_uncertain | `Uncertain, 0` -> `TemporaryRefusal, 0` | 49 Expected Uncertain, actual TemporaryRefusal | 49 same (both cases) | MATCH |
| 1c | 15 create_sends_the_contract_request | send(): always `get` | 62 `'POST'` vs `'GET'` | 62 same | MATCH |
| 1d | 1 daily_block_expires_at_midnight_utc | `'>'` -> `'>='` | 28 `true is false` | 28 same | MATCH |
| 1d | 4 clear_writes_evidence | `'flag.clear'` -> `'flag.clr'` | 62 arrays identical, `1 => 'flag.clear'` vs `'flag.clr'` | 62 same | MATCH |
| 1d | 9 an_unparked_unconfirmed_row_holds_a_slot | `whereNull('parked_at')` -> `whereNotNull('parked_at')` | 126 `2 is identical to 0` | 126 same | MATCH |
| 1d | 15 no_job_is_queued_when_the_grant_rolls_back | remove `->afterCommit()` | 237 `1 is identical to 0` | 237 same | MATCH |

Result: 16/17 MATCH, 1 line-only mismatch.

Final `git status --porcelain`: (empty)

---

# Appendix F: the Redactor fix (agent report, verbatim)

## Item 1 Redactor: RED report

Status: RED_READY. Test commit dc20959 (tests/ only, no stub commit per brief). git status --porcelain: empty.

## RED lines (against current app/Audit/Redactor.php)
- strips_signature_from_signed_image_url (RedactorTest.php:30): `expect($out['other'])->toBe('https://cdn.x/i/abc.png');` actual 'https://cdn.x/i/abc.png?sig=1'
- strips_query_from_urls_under_any_key_and_inside_text (:73): `expect($out)->toBe([...])` actual keeps 'https://cdn.x/r/a.png?sig=1&exp=2', 'http://u:p@h.y:81/p/q.png?k=v#f', 'see https://cdn.x/a.png?sig=1&exp=2 now', 'https://cdn.z/a/b?x=1'
- no_recorded_fixture_url_keeps_a_query_after_redaction: PASSES now. No current fixture (body or raw_body, 16 files) contains a URL with a query, so it only guards future fixtures; its RED is covered by the two tests above, as the brief allows.

## Traces (value -> source)
- 'https://cdn.x/i/abc.png': spec §14.3 (host and path only), hand-derived from the input.
- test 2 values: hand-derived from §14.3 and controller ruling (scheme+host+path; userinfo, port, query, fragment dropped; embedded text keeps surrounding words). 'see ... now' example is verbatim from the brief.
- fixture test: regex from the brief; fixture list read from the directory. Uses __DIR__ since Unit tests have no app container (base_path fails).

covers(Redactor::class) already declared. Pint passes on the file.

## RED correction: fixture guard test
- First attempt with temp fixture zz_tmp_red.json PASSED against the current Redactor: the test was vacuous. json_encode escaped slashes (https:\/\/), so the regex never matched. Test bug in my dc20959.
- Fix da759c2 (tests only): json_encode(..., JSON_UNESCAPED_SLASHES). Re-run with the temp fixture against the then-current Redactor: `zz_tmp_red.json Failed asserting that 1 is identical to 0.` (line 94). Without the temp file it passes. Temp file deleted; git status empty.

## GREEN
- Fix 574d8d3 `fix(audit): redact query strings from every URL (§14.3)`: app/Audit/Redactor.php only; preg_replace_callback over `#https?://[^\s"'`<>]+#i` calling stripUrl.
- Gates: pest 534 passed (3918 assertions); phpstan errors 0; pint passed.
- Mutation 1: 48 mutations, 1 survivor (UnwrapStrtolower line 40, image_url key match), 97.92%.
- Killed by test 66f2a20 (image_url_key_is_matched_case_insensitively_for_unparseable_values). RED shown on the mutant: `'IMAGE_URL' => '[redacted]'` expected, actual 'not a url?sig=1'. Mutant reverted by restoring the fixed file (not git checkout, which would have discarded the uncommitted fix).
- Mutation 2: 48 tested, Score 100.00% (pest 535 passed).
- No existing test needed editing. Final git status empty.
