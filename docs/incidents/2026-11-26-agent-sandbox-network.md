# Incidents 2026-11-26: the agent sandbox's network and identity (INC-1 to INC-5)

- **Context:** Task 1b of the Phase 1 plan built the agent sandbox (`.devcontainer/`, `compose.agent.yml`). Its outgoing firewall (`.devcontainer/init-firewall.sh`) is adapted from Anthropic's reference dev container, made stricter (no SSH, no host network, no LAN, no Pixelforge).
- **Authors:** Claude (the owner's session), reviewed by the owner.
- **Blameless format:** the aim is the mechanism, not the person. Where a mistake was Claude's, it says so plainly, because that's what makes the lesson usable.

---

## INC-1: The firewall flushed Docker's DNS rules
- **Severity:** S2 (the sandbox was unusable, and briefly unprotected) · **Status:** resolved
- **Detected by:** the owner (`ERROR: cannot resolve api.anthropic.com`) · **Resolved by:** Claude

**Summary.** The first run of `init-firewall.sh` failed to resolve any domain. It exited before setting the `DROP` policies, leaving the container **with no DNS and no firewall**.

**Impact.** The sandbox couldn't start. Until it was fixed, the container ran with `ACCEPT` policies, so it **wasn't isolated**. No agent was running at the time, so nothing was exposed.

**Root cause.**
- Docker's embedded resolver (`127.0.0.11`) depends on NAT rules inside the container that redirect port 53 to its real port. The script ran `iptables -t nat -F`, which deleted those rules.
- **Anthropic's reference script saves and restores those rules first** ("Extract Docker DNS info BEFORE any flushing"). Claude removed that step when adapting the script, without understanding why it was there.
- **Evidence:** after the run, the `nat` table was empty, and `dig` reported `connection refused` from `127.0.0.11#53`.

**Resolution.**
- The script saves the `127.0.0.11` NAT rules before flushing and restores them afterwards.
- It **refuses to run** if those rules are already missing, telling you to recreate the container.

**Verification.** In a recreated container, the firewall printed `firewall ok`, policies were `DROP`, and Docker DNS resolved names. Outside DNS (`1.1.1.1`), SSH, Pixelforge and `host.docker.internal:3306` were all blocked. Packagist returned 200 and PostgreSQL was reachable.

---

## INC-2: GitHub IP rotation blocked the plugin install
- **Severity:** S2 (work blocked) · **Status:** resolved
- **Detected by:** the owner (`Failed to connect to github.com port 443 after 4 ms`) · **Resolved by:** Claude

**Summary.** Installing the superpowers plugin (`git clone https://github.com/obra/superpowers.git`) was rejected by the firewall.

**Root cause.**
- The firewall allowed **the IP addresses each domain resolved to when it started**. GitHub rotates the addresses behind its names.
- **Evidence:** the allowlist held `140.82.121.3`, `.6` and `.10`, while a GitHub domain was answering with `140.82.121.5`.
- **Anthropic's reference allows GitHub's published ranges** (`api.github.com/meta`). Claude had removed that to be stricter.

**Resolution.** At startup, the firewall reads GitHub's published IPv4 ranges (`web`, `api`, `git`) and adds them to the allowlist. Two new checks require `github.com` and `codeload.github.com` to be reachable.

**Verification.** All 12 GitHub front-end addresses in `140.82.121.0/28` connected. The clone succeeded (`CLONE_OK`). Pixelforge and example.com were still blocked.

---

## INC-3: Placeholder Git identity baked into the agent container
- **Severity:** S2 (it would have misattributed commits, losing the owner's contribution credit) · **Status:** resolved
- **Detected by:** the agent (Batch A report: "the identity is the placeholder `x <y>`") · **Resolved by:** the owner (recreating the container) and Claude (a new safeguard)

**Root cause.**
- While debugging INC-1 and INC-2, Claude ran `docker compose … up --force-recreate` with placeholder values `AGENT_GIT_NAME=x AGENT_GIT_EMAIL=y`, which it had used for read-only commands. `up` **baked those values into the new container.**
- Two baselines were then committed as `x <y>`. They stayed inside the container and were never exported.

**Resolution.**
- The owner recreated the container with his real identity, stored in his Windows user environment.
- **New safeguard:** `scripts/apply-patches.ps1` refuses any patch whose `From:` email isn't the owner's `git config user.email`.

**Verification.** `printenv` in the container showed the owner's name, and his email matching his Git configuration (masked here).

**A related confusion, also recorded.**
- **What happened:** checking the identity from PowerShell 5.1 showed only the name.
- **Why:** PowerShell 5.1 strips embedded double quotes when passing arguments to native programs. Bash then received `echo $GIT_AUTHOR_NAME <$GIT_AUTHOR_EMAIL>` and treated `<` and `>` as redirections.
- **Use instead:** `docker compose -f compose.agent.yml exec agent printenv GIT_AUTHOR_NAME GIT_AUTHOR_EMAIL`, which needs no inner quotes.

---

## INC-4: A firewall re-run locked out the agent session
- **Severity:** S2 (the agent session was cut off from Anthropic's API for minutes) · **Status:** resolved
- **Detected by:** the owner (`No response from the API after 3m · retrying once`) · **Resolved by:** Claude

**Summary.** Claude had told the agent it was safe to re-run the firewall to refresh rotated addresses. When it did, the agent locked itself out completely.

**Root cause.**
- On a **re-run**, the policies are already `DROP` from the first run.
- The script cleared all rules, then fetched GitHub's ranges over HTTPS **before** putting any HTTPS or established-connection rules back. The fetch was blocked, and `set -e` stopped the script halfway.
- **Evidence:** the policies were `DROP`, and only the loopback and DNS rules existed, with nothing for established connections or HTTPS.
- **"Safe to re-run" was claimed without ever being tested** (Claude's error).
- **A second gap, found while fixing it:** the first-run order (resolve names, then set `DROP` at the end) left a few seconds where the container was **fully open**. An agent that could trigger a re-run could have opened a lasting connection to any site in that window.

**Resolution** (the script rewritten for both re-runs and security):
1. **`DROP` policies are set first**, so there's never an open window.
2. Established connections are allowed again immediately, so the agent's live session survives.
3. **The previous allowlist keeps working** throughout the rebuild, so a failed step can't lock everything again.
4. HTTPS is opened only to `api.github.com`'s current addresses, only for fetching the ranges, and the rule is removed straight after.
5. The new allowlist is built as a separate set, then **swapped in atomically** (`ipset swap`).

The fixed script was installed into the running container (`docker cp`, owned by root, mode 0755) to restore the agent session without restarting it.

**Verification (each scenario actually run):**
- from the locked state → `firewall ok`;
- a re-run **while a rate-limited download was in progress** → `firewall ok`, and the download finished (`200 4174590`, `curl_exit=0`);
- a third consecutive run → `firewall ok`;
- afterwards, exactly one HTTPS rule and one `allowed-domains` set; Pixelforge and example.com blocked; `api.anthropic.com` reachable.

---

## INC-5: Packagist unreachable, because IP allowlisting can't follow a 3-second DNS TTL
- **Severity:** S2 (it blocked `composer install`, so Batch A) · **Status:** **resolved 2026-11-26** by an architectural change (the owner chose option A, a hostname proxy, made reusable). See "Resolution" at the end of this section.
- **Detected by:** the agent (Batch A: "the firewall blocks repo.packagist.org"), confirmed by Claude

**Evidence.**
- Packagist failed **one minute after** a successful self-test.
- `dig repo.packagist.org` answers `repo.packagist.org. 3 IN A 169.150.247.36`: **a 3-second TTL**, with an address (`169.150.247.36`) **not in** the allowlist. Earlier answers were `169.150.247.40`.

**Root cause (architectural).**
- **The firewall decides by IP address, but the policy we want is about hostnames.** That gap caused INC-2 and INC-5, and it explains why INC-4 needed so careful a re-run.
- CDNs (Packagist's, GitHub's, Cloudflare's for npm) change addresses within seconds. A snapshot of addresses can't stay correct, and **re-running the firewall more often only shrinks the window.**
- **There's also a security weakness:** sites sharing a CDN share addresses. Pixelforge sits behind Cloudflare, like npm. An IP allowlist can't tell them apart reliably; only the self-test happened to catch it.

**Proposed fix (an owner decision): an egress proxy that allows by hostname.**
1. **A small forward proxy** (for example Squid or tinyproxy, version pinned under the cooldown policy) runs as its own service in `compose.agent.yml`. It's the only container with internet access, and it allows `CONNECT` only to the allowlisted **hostnames** on port 443.
2. **The agent container gets no direct internet route.** It sits only on the internal network, and its firewall allows nothing but the proxy's address and the local PostgreSQL and Valkey.
3. **The agent's tools use `HTTPS_PROXY` and `HTTP_PROXY`.** Claude Code's network documentation describes proxy configuration; Composer, npm, Git and curl all honour these variables. Whether each one works through it is verified as part of the fix, not assumed.
4. **Benefits:**
   - no more IP rotation failures;
   - no re-runs needed;
   - hostname-level policy (a site that only shares an address with an allowed one isn't reachable);
   - one log of every outbound connection, for the audit trail.
5. **What it doesn't solve:** domain fronting through a shared CDN, and DNS exfiltration. Both stay listed as known limits.

**Interim:** none is recommended. Re-running the firewall immediately before `composer install` *might* work, but it depends on the address not rotating mid-install, which is exactly the fragility this incident shows.

**Resolution (owner decision A5: option A, made reusable as the `agent-sandbox` kit, `D:\Freelance\agent-sandbox`, vendored at `.agent-sandbox/` version `a35fdb3`):**
- **The agent sits only on Docker network `sbx-internal` (`internal: true`), with no route out.** Its only exit is a **Squid proxy** (Debian trixie `squid 6.13-2+deb13u4`):
  - `CONNECT` on port 443 only, to `dstdomain -n` allowlisted **hostnames**;
  - IP literals and plain HTTP denied;
  - caching, ICP, HTCP, SNMP and the pinger off;
  - every request logged to stdout;
  - running read-only, with `cap_drop: ALL` and `no-new-privileges`.
- **The agent container now has `cap_drop: ALL` and `no-new-privileges`, and no `sudo`.** `iptables`, `ipset` and `init-firewall.sh` were removed. **The whole class of firewall incidents (INC-1, INC-2, INC-4, INC-5) is gone by construction.**
- **The checks can't be tampered with:** `sandbox-check.sh` and the allowlists are mounted **read-only** from the owner's repository at `/sandbox`.

**Verification (`docker exec pixelforge-agent-agent-1 bash /sandbox/bin/sandbox-check.sh` → `sandbox-check: ok`, 28 checks):**
- not root; **no default route**; **no effective capabilities**;
- **external DNS doesn't resolve from the agent.** The previously stated "DNS-based exfiltration" limit **no longer applies**, because Docker's internal network doesn't forward external names;
- blocked: direct HTTPS to the internet and to an allowlisted host; `host.docker.internal`; an unlisted host, an IP literal and plain HTTP through the proxy; `https://pixelforge.promptedit.dev`;
- reachable: all 17 allowlisted hosts.

**Per-tool tests through the proxy:**
- Composer: metadata for `laravel/framework` (it listed v13.44.1), and a real `create-project brick/math 0.14.8` (the zip was downloaded and extracted);
- npm: `npm view vite-plus@1.5.1` and `npm pack is-number@7.0.0`;
- Git: `git clone https://github.com/brick/math.git`;
- curl to `api.anthropic.com`: reachable.

**The proxy log confirmed** Packagist served from **two different addresses** (`169.150.247.34`, `.39`) in one run, handled transparently: `TCP_TUNNEL/200 CONNECT repo.packagist.org:443 169.150.247.39`.

**Still to confirm:** a live Claude Code session through the proxy. Its docs state it "respects standard proxy environment variables", but **this is checked when the owner restarts the agent session**.

**Remaining known limit:** domain fronting through a shared CDN.

---

## Cross-incident lessons
1. **Don't make a reference configuration stricter line by line without knowing why each line is there** (INC-1, INC-2). Before deleting a line, find out what it protects against.
2. **"Safe to re-run" and similar guarantees need a test that exercises them** (INC-4). The verification log now includes re-run and live-connection tests.
3. **Diagnostic commands can change state:** `compose up` isn't read-only (INC-3). Read-only checks use `docker exec` by container name, never with placeholder environment values.
4. **When several fixes trace back to one design choice, change the design** (INC-5). Three IP-related patches in a day pointed to the wrong layer: hostnames, not addresses.
5. **Gates that verify, rather than trust, catch what slips through** (INC-3: the author check in `apply-patches.ps1`).

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| A1 | DNS NAT save and restore in the firewall | Claude | done |
| A2 | GitHub published ranges in the firewall | Claude | done |
| A3 | Author-email gate in `apply-patches.ps1` | Claude | done |
| A4 | Firewall safe to re-run: DROP first, previous allowlist kept, atomic swap; tested | Claude | done |
| A5 | Decide on the hostname-based egress proxy (INC-5) | Owner | done: option A, reusable |
| A6 | Implement and verify the proxy (Squid, pinned; each tool tested) | Claude | done (`agent-sandbox` `a35fdb3`) |
| A7 | Commit the migration to the kit and these records | Owner | open |
| A8 | Confirm a live Claude Code session through the proxy | Owner | open |
| A9 | Apply the kit to Kurla, reviewing each Kurla safeguard (`D:\Freelance\security-tool\docs\todo-2026-11-26-migrate-kurla-to-agent-sandbox.md`) | Owner + Claude | after the assessment |
