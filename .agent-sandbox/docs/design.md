# agent-sandbox: design (short)

- **Date:** 2026-11-26
- **Status:** awaiting the owner's approval
- **Origin:** Pixelforge incidents INC-1 to INC-5. The IP-based firewall can't follow CDN address rotation (Packagist's DNS TTL is 3 s).

## Intent
A **reusable** sandbox kit for running coding agents (Claude Code) on any project, first Pixelforge, then Kurla. Its properties:
- the agent can reach **only allowlisted hostnames**;
- it **can't reach the host machine or the LAN**;
- it holds **no secrets and no `.git`**;
- its work returns **only as patches** the owner reads and applies.

It replaces per-project firewalls, separate Windows users, and disk permission tricks.

## Approaches considered
| Approach | Verdict |
|---|---|
| **A. A hostname-allowlist egress proxy (Squid) + an internal-only network for the agent** | **Chosen:** it allows by name, so no IP rotation problems; it logs every connection; the agent needs no privileges |
| B. An iptables IP allowlist (the current design) | Rejected: INC-2, INC-4 and INC-5 (rotation, re-run fragility); co-tenant CDN addresses |
| C. Internet open but private ranges blocked | Rejected by the owner: exfiltration and second-stage downloads stay possible |

## Architecture
```
 host (Windows, Docker Desktop)
 └─ compose project "<project>-agent"
     ├─ network sbx-internal (internal: true, no route out)
     │    ├─ agent      non-root; no added capabilities; no sudo; HTTPS_PROXY=http://proxy:3128
     │    ├─ postgres / valkey / … (project services, internal only)
     │    └─ proxy      (also on sbx-egress)
     └─ network sbx-egress (normal)
          └─ proxy      Squid: CONNECT to allowlisted hostnames on :443 only; logs every request to stdout
```

- **The agent has no route to the internet, the host or the LAN.** Its only way out is `proxy:3128`.
- **Squid:**
  - CONNECT only, port 443 only;
  - `dstdomain` allowlist from a mounted file;
  - denied: plain HTTP, IP-literal destinations, everything else;
  - caching, ICP/HTCP and cache digests off (this also removes the attack surface of several 2026 Squid advisories).
- **Base images:** `debian:trixie` pinned by digest, with `squid` pinned to the Debian security-maintained version.

## Kit layout (repository `D:\Freelance\agent-sandbox`, vendored into each project)
```
proxy/Dockerfile, proxy/squid.conf
compose.sandbox.yml            networks + proxy service; projects `include:` it
scripts/install.ps1            copies the kit into <project>/.agent-sandbox/ with a VERSION stamp
scripts/sync-to-agent.ps1      generalised (project name, volume names from config)
scripts/apply-patches.ps1      generalised; protected paths always include .agent-sandbox/
scripts/agent/baseline.sh, export-patches.sh, sandbox-check.sh
templates/incident.md, docs/runbook.md
```

**Per-project file `<project>/agent-sandbox.json`:**
- `project`: the compose project name;
- `allowlist`: extra hostnames, appended to a base list of Claude Code's required domains;
- `protected_paths`;
- `spec_mount`: the host path mounted read-only at `/spec`;
- `out_dir`;
- `services`: the internal services.

**What each project still provides:**
- its own **agent image** (its toolchain, for example PHP/Node or Rust), following the kit's conventions (non-root, `GIT_DIR` outside the work tree, proxy variables);
- its own `compose.agent.yml`, which `include:`s the kit.

## Verification: `sandbox-check.sh`, run on every start and recorded
It **must fail** if any of these succeeds:
- a direct connection to the internet;
- a connection to `host.docker.internal`;
- a connection to a LAN address (the default gateway range);
- a request through the proxy to a host that isn't allowlisted;
- CONNECT to an IP literal;
- plain HTTP through the proxy.

It **must succeed** for every allowlisted host through the proxy.

**Tested per tool:** Claude Code, Composer, npm, Git, curl (and Cargo for Kurla).

## Non-goals and known limits
- **Not covered:** domain fronting through a shared CDN, and DNS-based exfiltration (the agent resolves names through Docker's DNS, which reaches the host's resolver).
- **Not a VM:** the boundary is Docker Desktop's Linux VM plus namespaces.

## Rollout
1. Build the kit; prove it in Pixelforge (replacing `.devcontainer/init-firewall.sh`, the `NET_ADMIN` capability and the `sudo` rule).
2. Update the Pixelforge runbook and the INC-5 record.
3. **Kurla:** apply the kit. Then list each existing Kurla safeguard (the Windows user `kurla-agent`, the D:\ deny ACLs, the agent GitHub account and fork, tokens) and say whether the kit replaces it. **The owner decides each item.**
