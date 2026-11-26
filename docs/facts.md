# Facts ledger: Pixelforge Studio (Task 1)

- Researched 2026-11-26 by Claude in the owner's session, from official sources.
- Each entry has its source, a short verbatim quote, a status, and the **decision** it implies.
- Status:
  - **Verified:** quoted verbatim.
  - **Summary-only:** the fetch tool summarised the page; not read verbatim.
  - **Unverified:** not found; the design uses the safe default stated.
- This file moves into the app repository (`docs/facts.md`) at scaffold time.

---

**F1 · `pcntl` and job timeouts.**
- **Verified:** https://laravel.com/docs/13.x/queues: "Releasing a job back onto the queue will still increment the job's total number of attempts." and "The job is manually released back to the queue using `$this->release()`."
- **Verified:** https://laravel.com/docs/13.x/events: "If both `retryUntil` and `tries` are defined, Laravel gives precedence to the `retryUntil` method."
- **Verified:** php.net: `pcntl` "will not function on non-Unix platforms (Windows)".
- **Summary-only:** "The PCNTL PHP extension must be installed in order to specify job timeouts."; `--timeout` default 60 s.
- **Decision:**
  - The image includes `pcntl` (Linux); the Windows host is never used to run jobs.
  - `SubmitGeneration` has `$timeout = 30` (well under the 3 min stale threshold) and `retryUntil()` = `cycle_started_at` + 2 min.
  - **A budget wait never calls `release()`.** It dispatches a fresh job with `->delay()` and deletes the current one, so attempts aren't consumed (Opus F-16 confirmed).

**F2 · URL fragments aren't sent to the server.**
- **Verified:** https://developer.mozilla.org/en-US/docs/Web/URI/Fragment: "The fragment is not sent to the server when the URI is requested" (citing RFC 3986 §3.5).
- **Decision:** the invite token stays in the fragment, as designed (§8).

**F3 · brick/math exact division.**
- **Verified:** https://github.com/brick/math: "you can use `dividedByExact()`, which will automatically compute the required scale"; "`dividedByExact(11)` throws `RoundingNecessaryException`".
- **Verified:** "The `of()` factory method does not accept `float` values". Latest is 1.0.0 (12 Sep, "First stable release").
- **Decision:**
  - `providerCost` uses `->dividedByExact(1_000_000)`.
  - The test `rejects_float_rates` asserts that a float input throws (the library's own guard, plus our `string` type on rates).
  - brick/math is pinned at 1.0.0 (outside the cooldown).

**F4 · "Characters" means Unicode code points.**
- **Verified:** https://pixelforge.promptedit.dev/docs: "about one token per 4 characters of prompt (Unicode characters, not bytes), so estimate `ceil(characters / 4)`".
- **Verified:** the prompt parameter: "At most 4,000 characters." (the unit isn't restated for the limit).
- **Decision (changes C-3):**
  - The **estimate uses code points** for both bounds: `t = ceil(codepoints/4)`.
  - **Validation:** code points ≤ 4,000 **and** bytes ≤ 16,000. The second check is a defensive upper bound in case the limit is ever counted differently, so an emoji prompt can't cause a 422.
  - The spec's §5.2 and the plan's Task 4 multibyte test are updated accordingly.

**F5 · Excluding the webhook route from request-forgery protection.**
- **Verified:** https://laravel.com/docs/13.x/csrf: `$middleware->preventRequestForgery(except: [...])`, and "you should place these kinds of routes outside of the `web` middleware group".
- **Decision:** the webhook routes are in `routes/webhooks.php`, outside `web`, **and** listed in `preventRequestForgery(except: ['webhooks/pixelforge/*'])`.

**F6 · The scheduler inside the container.**
- **Verified:** https://laravel.com/docs/13.x/scheduling: `schedule:work` "will run in the foreground and invoke the scheduler every minute"; `->everyThirtySeconds()` exists; "it is recommended that all sub-minute tasks dispatch queued jobs or background commands".
- **Decision:**
  - supervisord runs `schedule:work`.
  - `reconcile:tick` runs `everyThirtySeconds()` and only reads Valkey; when work is due, it dispatches a `ReconcileDue` job on the `default` queue.

**F7 · Neon compute and storage.**
- **Verified:** https://neon.com/docs/introduction/plans: "compute size × hours running = CU-hours"; "Computes that are suspended do not accrue CU-hours"; free plan scale-to-zero "5 min inactivity; cannot disable"; 100 CU-hours a project.
- **Verified, storage:** "1 GB of Postgres storage per project"; when it's exceeded, "operations that increase storage (inserts, updates, and deletes) to fail"; "your compute stays available".
- **Decision:**
  - The idle estimate stands (hourly pass ≈ 24 × 5 min × 0.25 CU ≈ 15 CU-h a month).
  - **Hitting 1 GB would stop money writes, so it's critical:** the storage guard (§6.9) stops **image** storage at 80% of 1 GB **total database size** (`pg_database_size`), and raises an owner alert at 70%.

**F8 · Do image downloads count towards the per-minute limit?**
- **Unverified:** the docs don't say. Image URLs are on the same host (`https://pixelforge.promptedit.dev/images/gen_….png?expires=…&signature=…`).
- **Decision (safe default):** `StoreImage` takes a token from the label's budget (purpose `image`). It's lowest priority: refused whenever ≤ 10 remain.

**F9 · Overlapping deploys and running a job on one server only.**
- **Verified:** https://render.com/docs/deploys: "your _original_ instance continues to receive all incoming traffic while the new instance is spinning up"; "After 60 seconds, Render sends a `SIGTERM`".
- **Verified:** scheduling docs: `onOneServer()` needs the "`database`, `memcached`, `dynamodb`, or `redis` cache driver".
- **Decision:**
  - Every scheduled job uses `onOneServer()->withoutOverlapping()` on Valkey.
  - Workers may briefly overlap; correctness doesn't depend on a single worker (row locks, advisory locks, idempotency).

**F10 · Render deploy hooks and auto-deploy.**
- **Verified:** https://render.com/docs/deploy-hooks: "send a basic `GET` or `POST` request to your service's deploy hook URL".
- **Verified:** https://render.com/docs/deploys: auto-deploy "*Off* | Disables auto-deploys".
- **Inferred:** deploy hooks are available on the free plan, since the free page lists no such restriction.
- **Decision:** as designed. Task 0: the owner turns auto-deploy **Off** and copies the hook URL into the GitHub `production` environment.

**F11 · The UTC time zone on Neon.**
- **Unverified:** `ALTER ROLE … SET timezone` is standard PostgreSQL, but no Neon page confirms it.
- **Decision (belt and braces):**
  - Laravel's `pgsql` connection config `'timezone' => 'UTC'` (sent as `SET` on connect; allowed, because we use a **direct** connection);
  - plus `ALTER ROLE pf_app SET timezone='UTC'` and the same for `pf_owner`, run by the owner in Task 0;
  - `doctor` hard-checks `SHOW timezone` = `UTC`.

**F12 · Render Key Value `noeviction` and `CONFIG GET`.**
- **Verified:** https://render.com/docs/key-value: "You select a policy on instance creation and can change it later"; "For job queues, … `noeviction`".
- **Unverified:** whether `CONFIG GET` is allowed.
- **Decision:** the owner sets `noeviction` at creation (Task 0). `doctor` tries `CONFIG GET maxmemory-policy`: wrong value → warning; refused → warning; never fatal.

**F13 · Restricting the tunnel's paths.**
- **Unverified:** the Cloudflare ingress docs page returned 404.
- **Decision:** restricted **in nginx** (`docker/nginx/tunnel.conf` only serves `/webhooks/`, everything else 404), as already planned. That's tested in Task 2. cloudflared simply points at that server block.

**F14 · Release dates.**
- **Verified:** PostgreSQL 18.7 "Release date: 2026-11-12" (https://www.postgresql.org/docs/release/18.7/), exactly 14 days old today, and a security release anyway.
- **Verified:** Composer 2.11.3 released 24 Nov (Latest), changelog "Security: Fixed arbitrary code execution…".

**F15 · nginx for Debian trixie.**
- **Verified:** https://nginx.org/en/linux_packages.html lists `13.x "trixie"` (x86_64, arm64), with the repository setup, key fingerprint `573BFD6B3D8FBC641079A6ABABF5BD827BD9BF62`, and a pin to `origin nginx.org`.
- **Unverified:** that 1.30.8 is present in the repository.
- **Decision:** the Dockerfile installs from nginx.org's stable repository with `nginx=1.30.8-1~trixie`. The build fails if that version isn't available, and `doctor` checks `nginx -v`.

**F16 · The Fortify advisory.**
- **Verified:** https://github.com/laravel/fortify/security/advisories/GHSA-72pr-vgpx-x986: affected "<1.44.0", patched ">=1.44.0". v1.44.0 was released 24 Nov.
- **Decision:** laravel/fortify **1.44.0**, a cooldown exception for GHSA-72pr.

**F17 · The coverage driver for `pest --mutate`.**
- **Verified:** PCOV's latest is 1.0.12 (2024-12-04), "PHP 7.1.0 or newer", with **no statement of PHP 8.5 support**.
- **Verified:** Xdebug "3.5.3 / Release date: 2026-06-08", latest, with a PHP 8.5 build.
- **Decision:** **Xdebug 3.5.3** in `XDEBUG_MODE=coverage`, in the dev and CI images only, never in production.

**F18 · The CI image scanner.**
- **Verified:** Trivy's advisories include **GHSA-69fq-xp46-6x23, "Trivy ecosystem supply chain temporarily compromised" (Critical, 21 Mar 2026)**, and trivy-action has GHSA-9p44-j4g5-cfx5 (script injection).
- **Verified:** Grype's latest is v0.122.1 (18 Nov, 8 days old).
- **Decision:**
  - **Grype**, at the newest release that's ≥ 14 days old when Task 2 runs (v0.122.1 is too new under the cooldown).
  - Installed from the GitHub release with its checksum verified, and run directly. No third-party Action.

**F19 · The agent's firewall.**
- **Verified** (Claude Code's reference container):
  - default `DROP` on INPUT, FORWARD and OUTPUT;
  - sudoers `node ALL=(root) NOPASSWD: /usr/local/bin/init-firewall.sh` (scoped to the script);
  - `--cap-add=NET_ADMIN` and `NET_RAW`;
  - the reference **also allows outbound TCP 22, the host's /24 network, and all GitHub IP ranges**.
- **Verified** (https://code.claude.com/docs/en/network-config): the required domains are api.anthropic.com, claude.ai, claude.com, platform.claude.com, mcp-proxy.anthropic.com, downloads.claude.ai, storage.googleapis.com, registry.npmjs.org, bridge.claudeusercontent.com, github.com, raw.githubusercontent.com, code.claude.com.
- **Decision (stricter than the reference):**
  - Allow: the required domains above, plus `repo.packagist.org`, `packagist.org` and `codeload.github.com` (Composer downloads), and `api.github.com` (Composer metadata).
  - **Drop:** outbound TCP 22, **the host's /24** (so it can't reach the owner's Laragon services or LAN), and the GitHub IP ranges as a whole.
  - Default `DROP`. The sudoers entry is scoped to the firewall script only, and the user isn't root.
  - Self-test: `pixelforge.promptedit.dev` and `example.com` must fail; `repo.packagist.org` must succeed.

**F20 · Windows bind-mount performance.**
- **Verified:** https://docs.docker.com/desktop/features/wsl/best-practices/: "Performance is much higher when files are bind-mounted from the Linux filesystem, rather than accessed from the Windows host filesystem."
- **Decision (changes §13.3 and Task 1b):**
  - The agent's working copy lives in a **Docker named volume `pf-agent-work`**, not on `D:\`.
  - `sync-to-agent.ps1` copies the owner's repository, **excluding `.git`**, into the volume (via a throwaway container).
  - Patches come out through a **small bind mount `D:\pixelforge-work\out`** (write-only use by the agent).

**F21 · `Context` and database events.**
- **Verified:** https://laravel.com/docs/13.x/context: "Information added to the context is also made available to jobs dispatched to the queue." `Context::addHidden()` is "not appended to logs".
- **Verified:** `DB::listen` receives `QueryExecuted` (`sql`, `bindings`, `time`).
- **Unverified:** transaction events on the database page.
- **Decision:**
  - The request ID goes in `Context`; operational SQL logging uses `DB::listen`.
  - **We don't rely on transaction events:** evidence rows are written explicitly inside the transaction service.

**F22 · Render log retention.**
- **Verified:** https://render.com/docs/logging: "*Hobby* | 7 days"; no row for Free.
- **Decision:** the external anchor in Render's logs (§14.2) is honest for **at most ~7 days**. The spec's limitation note says so.

**F23 · Neon roles and grants.**
- **Verified:** https://neon.com/docs/manage/roles: "Neon enforces a limit of 500 roles per branch"; "Roles created with SQL… must be granted permissions explicitly".
- **Verified:** database-access: `GRANT SELECT, INSERT, … ON ALL TABLES IN SCHEMA … TO …`.
- **Decision:**
  - Task 0 creates `pf_owner` (schema owner) and `pf_app` by SQL.
  - Each migration ends with explicit grants: `pf_app` gets `SELECT, INSERT, UPDATE, DELETE` on ordinary tables, and **only `SELECT, INSERT` on `audit_events`**, plus sequence `USAGE`.
  - `ALTER DEFAULT PRIVILEGES` isn't relied on.

**F24 · The client IP behind Render.**
- **Unverified:** no Render page names the header.
- **Decision:** we **don't need a client IP**. We always verify first, and verified requests are never throttled. Failed verifications use a **route-wide** counter that only limits how much we *log* (at most 60 log lines a minute). Nothing depends on knowing the attacker's IP.

**F-health · Laravel's `/up` route.**
- **Verified:** https://laravel.com/docs/13.x/deployment: it "will return a 200 HTTP response if the application has booted without exceptions"; a database check needs a `DiagnosingHealth` listener.
- **Decision:** we add no such listener, so `/up` never touches PostgreSQL (UptimeRobot and Render health checks keep Neon asleep). Render's health check path is `/up`.

**F-http · The HTTP client.**
- **Verified:** https://laravel.com/docs/13.x/http-client: "By default, the HTTP client will timeout after 30 seconds"; "an instance of `Illuminate\Http\Client\ConnectionException` will be thrown"; `connectTimeout`.
- **Decision:** `Http::timeout(10)->connectTimeout(5)`. A `ConnectionException` is classified as `Uncertain`.

**F-fortify · Disabling password reset and email verification.**
- **Verified:** https://laravel.com/docs/13.x/fortify shows `Features::resetPasswords()` and `Features::emailVerification()` as entries in the `features` array.
- **Unverified:** that removing them disables the routes. The docs don't say it outright.
- **Decision:** remove both entries. Task 17's test asserts their routes return 404, so this is settled empirically.

**F-IMG** (image sizes): *pending Task 3 (the owner's measurement).*
