# INC-14: The recording plan assumed a Cloudflare domain the owner doesn't have
- **Date:** 2026-11-29 · **Severity:** S2 (it blocked Task 3's recordings, which Batch D depends on) · **Status:** resolved (tooling changed and verified; the recording itself is pending)
- **Detected by:** the owner ("I do not have a domain in Cloudflare") · **Resolved by:** Claude

## Summary
Task 3's `make record` needs a public HTTPS address so Pixelforge can deliver webhooks to the owner's machine.
- **The design used a named Cloudflare Tunnel run from a token** (`compose.tunnel.yml`, `CLOUDFLARE_TUNNEL_TOKEN`), whose public hostname must live on a domain in the owner's Cloudflare account.
- **The owner has no domain there.** The deployed app uses Render's `onrender.com` subdomain on purpose, so no domain was ever needed elsewhere.
- **Nobody checked this prerequisite** until the recording steps reached it.

## Root cause
- **Claude's planning share:** the spec and plan (Tasks 0–3) say "the tunnel" and "the tunnel token" without checking what that requires of the owner's accounts. The memory record of the hosting decision even says "no domain needed", and that held only for Render.
- **The same gap as INC-8 (`make` missing):** an owner-side prerequisite assumed instead of verified.

## Resolution
- **New `compose.quicktunnel.yml`:** the same pinned image (`cloudflare/cloudflared:2026.11.0@sha256:b94b96ed…f344`), run as a Cloudflare **Quick Tunnel** (`tunnel --no-autoupdate --url http://app:8081`). That gives a random `https://<words>.trycloudflare.com` address, with no account, token or domain.
- **`Makefile`:**
  - `TUNNEL_FILE` picks `compose.quicktunnel.yml` when `CLOUDFLARE_TUNNEL_TOKEN` is unset, and `compose.tunnel.yml` otherwise.
  - `make record` reads the address from cloudflared's log (up to 60 s), prints the webhook URL to set in the Pixelforge dashboard, and **waits for Enter** before anything is sent to Pixelforge. It writes the address to `storage/recordings/tunnel-url` (git-ignored), and passes it to `record.php` as `RECORD_TUNNEL_URL`, so the end-to-end probe still runs.
  - `make scrub` reads that file, so its output guard still refuses fixtures that contain the tunnel host.
  - `make tunnel` prints the Quick Tunnel address.
- **README:** the recording section is updated.
- **Fit with the design:** the tunnel only serves the owner's Dev recording and Dev webhooks (spec §9). Test and Prod webhooks go straight to Render. A changing address doesn't matter for a one-off recording, and the webhook URL is set once per run.
- **This change was made in the owner's session,** not by the agent, and is reviewed here. The agent gets it at the next sync.

## A stall found while testing
- The first test run hung with no progress for over 10 minutes. The owner stopped it.
- The stuck process was `docker run cloudflare/cloudflared…@sha256:…`: the image had never been pulled on this machine, and the pull stalled silently.
- A separate `docker pull` with a 300 s timeout then completed: `Status: Downloaded newer image`, with a digest matching the pin and 98,643,736 bytes.
- **Lesson:** pull new images as their own visible step, with a time limit, before using them in a test.

## Verification (Claude, the owner's machine, Docker 29.9.3, 2026-11-29)
The capture listener (`scripts/capture.php` under `php -S`, answering as `app`) plus a Quick Tunnel from the pinned image:
```
quick tunnel URL: https://<random>.trycloudflare.com     (within seconds)
POST /webhooks/pixelforge/dev -> 200
GET /                         -> 404
POST /other                   -> 404
captured deliveries: 1   (method POST, path /webhooks/pixelforge/dev, headers incl. Cf-Connecting-Ip)
```
- `make -n record`, `make -n scrub` and `CLOUDFLARE_TUNNEL_TOKEN=x make -n tunnel` expand to the intended commands in both modes.
- The first capture attempt saved 0 deliveries, because the test didn't set `RECORD_CAPTURE_DIR` (which `record.php` sets). That was a fault in the test, not the code; the rerun set it.
- **Note:** raw captures contain Cloudflare's headers, **including the owner's public IP**. They're git-ignored, and `make scrub` keeps only `Content-Type` and the `Pixelforge-*` webhook headers.
- **Still to verify:** the full `make record` run with the Dev key, which only the owner can do.

## Lessons
1. **Check every owner-side prerequisite against the owner's actual accounts and machine** (domain, tools, keys) when planning, not when the step comes due. This is the second time (INC-8).
2. **Pull new images as a visible, time-limited step** before using them in a test.

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| I1 | Quick Tunnel mode: compose file, Makefile, README | Claude | done |
| I2 | Live tunnel → capture test on the owner's machine | Claude | done |
| I3 | Before each owner-run step, list its prerequisites (accounts, domains, keys, tools) and confirm them with the owner | Claude | adopted 2026-11-29 |
| I4 | The full `make record` run | Owner | open |
