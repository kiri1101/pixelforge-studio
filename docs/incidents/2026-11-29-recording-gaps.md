# INC-15: Three fixtures weren't recorded: a random 503 wasn't retried, and the rate burst was too slow
- **Date:** 2026-11-29 · **Severity:** S3 (12 of 15 fixtures recorded; 3 wait for a second, targeted run) · **Status:** open (the fix is a Batch D opening item)
- **Detected by:** `make record`'s own summary (exit 3), diagnosed by Claude from the raw recordings

## Summary
The owner's first `make record` run (5 generations, 108 requests) produced 12 of the 15 recorded fixtures. Missing: `get_failed`, `webhook_failed` and `create_429_rate`.

## Root cause (evidence: `storage/recordings/raw/` and `record-output.txt`, git-ignored)
1. **`get_failed` and `webhook_failed`:** the `[fail]` create was refused with `503 overloaded` (`Retry-After: 2`; body `"Pixelforge is temporarily overloaded. Nothing was created; please retry shortly."`; `attempts: 1`).
   - `record.php` retries only `429`, so the `[fail]` generation was never created, and neither fixture could exist.
   - Pixelforge returns `503 overloaded` **at random** as well as on the `[overloaded]` keyword. That's real behaviour the app's retry policy (spec §6) must, and does, cover. The recorder didn't.
2. **`create_429_rate`:** 90 sequential `GET /v1/generations?limit=1` requests never reached the 60-per-minute limit.
   - Each round trip from the owner's connection takes about a second, so 90 sequential requests spread over more than a minute of the rolling window. At the `[fail]` call, `x-ratelimit-remaining` was still 57.
   - The burst needs to be **concurrent**.

## What went well
- The tunnel probe, all three webhook signatures ("signature verifies with the Dev secret: yes"), the ping, the replay header, the concurrency `429`, the policy `400` and the `503` were all recorded as designed.
- The scrubber's guard passed. Claude's independent scan of the 12 fixtures found no key, secret, tunnel host, owner IP, Cloudflare header, signed-URL query, raw ID or email. All webhooks verify with `whsec_test_fixture`.

## Resolution (Batch D opening item for the agent; owner re-records afterwards)
- `record.php` retries `503` (honouring `Retry-After`, with the same `Idempotency-Key`) for **every call except the deliberate `[overloaded]` one**, up to the existing attempt limit.
- The rate burst sends requests **concurrently** (for example `Http::pool` with 70 in flight) and stops at the first `429 rate_limit_exceeded`.
- A way to record **only named fixtures** (for example `RECORD_ONLY=get_failed,webhook_failed,create_429_rate`), so the second run costs about 1 generation, not 5.
- The four synthetic fixtures gain the real error shape's `"type"` field (`authentication_error`, `idempotency_error`, `invalid_request_error`, `rate_limit_error`).

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| J1 | Commit the 12 clean fixtures (Task 3 Step 5, partial) | Claude | done 2026-11-29 |
| J2 | Retry 503s, concurrent burst, `RECORD_ONLY`, synthetic `type` | Agent (Batch D opening) | open |
| J3 | A targeted second recording for the 3 missing fixtures | Owner, with Claude pre-running the steps | open |
