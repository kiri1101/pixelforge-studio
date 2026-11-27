# Incidents 2026-11-27: Batch B owner-run checks (INC-9, INC-10)
- **Context:** Claude ran Batch B's owner-run checks on the owner's machine before handing them over (action item C5), in a scratch worktree with the 11 Batch B patches applied on `6310b40`.
- **Authors:** Claude (the owner's session), reviewed by the owner.
- **Blameless format:** the aim is the mechanism, not the person.

---

## INC-9: `make test-infra` silently tested a stale image
- **Severity:** S2 (a verification step gave a result for code other than the code under review: a weakened safety property) · **Status:** resolved (Batch C patch `0001`, verified 2026-11-27)
- **Detected by:** Claude (it predicted the stale run from the compose file, then confirmed it) · **Asked to investigate by:** the owner

**Summary.** The first Batch B run of `make test-infra` exited 0 but reported `Tests\Feature\Infra\NginxRoutingTest` with 4 warnings. Batch B had moved that test to `tests/Infra` and removed the warnings. The run had used the `pixelforge-dev:local` image built at 01:42, before any Batch B change.

**Evidence.**
- The test path in the output was the pre-Batch-B path, `Tests\Feature\Infra\…`.
- `docker images` showed `pixelforge-dev:local` created at `2026-11-27 01:42`.
- After `docker compose -f compose.dev.yml build app` (image `04:47`), the same target printed `PASS Tests\Infra\NginxRoutingTest`, 4 passed (7 assertions), 0 warnings.

**Root cause.**
- **Compose builds a service's image only when the image is missing.** In `compose.dev.yml`, `migrate` and `app` both declare `build:` together with `image: pixelforge-dev:local`. Once that image exists, `docker compose run` (used by `make test-infra`) reuses it; it rebuilds only with `--build`.
- **The Makefile's `test-infra` target doesn't pass `--build`.** It came from Batch A, where the first run happened to build the image because none existed yet.
- **The agent's advice to refresh the image was wrong.** Its report said "rebuild the dev image: `make up`". `make up` can't run before Batch E, because the app's entrypoint calls `doctor` and `reconcile:rebuild-schedule`, which don't exist yet.
- **Why that advice was never tested:** the sandbox has no Docker (F-A4), so every owner-run instruction is written without being run. That is exactly the gap behind C5.
- **What made it dangerous rather than just confusing:** here the stale image happened to fail visibly (warnings). The opposite case looks identical: old, working code passes while the new code is broken. That would have been a false green.

**Resolution (Batch C, for the agent):** every Makefile target that uses `docker compose run` passes `--build`. That's `test-infra` now, and `check-pf-image` and `record` once OQ-B3 lands. The cost is small: an unchanged tree builds from cache in seconds.

**Verification** (Claude, the owner's machine, Git Bash, Batch C patch `0001` applied on `646244c`, 2026-11-27):
```
$ sed -i "s/…served by the webhook pool'/…served by the webhook pool RENAMED'/" tests/Infra/NginxRoutingTest.php
$ make test-infra
 Image pixelforge-dev:local Building
 Image pixelforge-dev:local Built
  ✓ webhook route is served by the webhook pool RENAMED
  Tests:    4 passed (7 assertions)        make exit: 0
$ git checkout -- tests/Infra/NginxRoutingTest.php   → tree clean
```
The change was picked up with no manual build. (The first attempt rebuilt too, but failed on `curl error 28` network timeouts to codeload.github.com while Composer was downloading packages: a transient on the owner's connection, not the fix.)

---

## INC-10: Web requests' operational logs never leave the container
- **Severity:** S2 (it defeats a safety property: the §14.2 daily chain-head anchor and the §14.1 operational tier depend on these lines reaching Render's logs) · **Status:** resolved (Batch C patch `0002`, verified 2026-11-27)
- **Detected by:** Claude, in the Batch B review, then tested

**Summary.** Task 5's `OperationalLogger` writes JSON lines to `php://stdout`. Under PHP-FPM, a worker's stdout is captured by the FPM master and written to FPM's `error_log`. Batch A's Dockerfile deletes `/usr/local/etc/php-fpm.d/*.conf`, which includes the official image's `docker.conf`, the file that points `error_log` at the container's stderr. So the lines go to a file inside the container.

**Evidence** (the Batch B dev image, the app started under supervisord, one `GET /` with `X-Request-Id: logcheck-1` → 200):
```
docker logs … | grep -c '"type":"http.request"'   → 0
php-fpm -tt  → error_log = /usr/local/var/log/php-fpm.log ; catch_workers_output = yes
grep -c http.request /usr/local/var/log/php-fpm.log → 3   (root-only file, -rw-------)
```

**Root cause.**
- **The trigger was Task 5,** which made a missing log destination matter.
- **The underlying cause dates from Batch A:** removing `docker.conf` also removed `error_log = /proc/self/fd/2`.
  - **The agent's Batch A review spotted it** ("removing `php-fpm.d/*.conf` drops `docker.conf`, so FPM logs don't go to stderr (§9.2)") and **deferred it as a Minor** for the final review.
  - **Claude listed it in the owner's Batch A review and didn't escalate it.**
  - Nobody re-triaged it when Task 5 began depending on stdout.
- **What's affected:** `http.*` and `db.*` from web requests, and the "one operational log line" for rejected webhooks (§6), which FPM serves too.
- **What isn't:** the queue worker and the scheduler, which run under supervisord with `stdout_logfile=/dev/stdout`. The daily anchor is written by the scheduler, so it probably reaches Render, but every request-driven line doesn't.
- **A second limit, by inspection:** FPM's `log_limit` defaults to 1024 bytes and splits longer lines. A `db.query` line with long SQL would arrive in Render broken into fragments that aren't valid JSON.

**Resolution (Batch C, for the agent):**
- Give FPM a global config that sets `error_log = /proc/self/fd/2` and raises `log_limit` above the longest operational line. Keep `decorate_workers_output = no` (already set), so lines arrive as bare JSON.
- Add an `infra` test proving it: after one HTTP request through nginx, the container's own output (not a file) contains that request's `http.request` line, with the request ID.

**Verification** (Claude, the owner's machine, Batch C patch `0002` applied):
- `docker/php/fpm-global.conf`: `[global] error_log = /proc/self/fd/2`, `log_limit = 8192`. The agent measured the longest line in the suite's operational output and chose about 5.7× that, which is also the official image's `docker.conf` value.
- `make check-logs` sends one `GET /` with `X-Request-Id: logcheck-1` through nginx. It requires exactly one `"type":"http.request"` line with that request ID in `docker logs`, and that the line is a single JSON object. **Exit 0.**
- `make test` (532 passed, 3884 assertions) and `make test-infra` (4 passed) still pass with the new config.

---

## Lessons
1. **A verification must prove which code it ran** (INC-9). When a check reuses a built image, rebuild it as part of the check, or the check only knows the image's age, not the code's.
2. **When a later task starts depending on a deferred Minor, re-triage the Minor right away** (INC-10). Deferral assumed nothing relied on FPM logging; Task 5 changed that.
3. **Instructions written where they can't be run are only proposals until someone runs them** (INC-9). C5 caught this one, and it stays in force.

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| D1 | `--build` on every `docker compose run` target (INC-9) | Agent (Batch C) | open |
| D2 | FPM `error_log` to stderr, raise `log_limit`, plus an infra test that a request's `http.request` line reaches container output (INC-10) | Agent (Batch C) | open |
| D3 | When deferring a Minor, name what would make it Important; reviewers re-check deferred Minors against each new task | Agent and Claude | adopted 2026-11-27 |
| D4 | Verify D1 and D2 on the owner's machine before handing over | Claude | open |
