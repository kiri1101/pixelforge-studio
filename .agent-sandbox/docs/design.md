# agent-sandbox: design

## Intent
A reusable kit for running a coding agent such as Claude Code on a project, inside Docker, with these properties:
- the agent can reach only allowlisted hostnames;
- it can't reach the host machine, the local network or the internet directly;
- it holds no secrets and no `.git` of the owner's repository;
- its work comes back only as patches that the owner reads and applies.

## Why a hostname proxy
The first version of this setup was a firewall inside the agent container that allowed the IP addresses of a list of domains, in the style of Anthropic's reference dev container. It kept breaking:
- CDNs rotate the addresses behind a name. One package registry answered with a DNS TTL of 3 seconds and an address that wasn't in the list a minute after a successful self-test.
- Refreshing the list meant re-running the firewall while the agent was connected, and one re-run locked the agent out of its own API.
- Sites behind the same CDN share addresses, so an IP allowlist can't reliably tell an allowed site from a forbidden one.

The policy we want is about names, so the kit enforces it by name.

| Approach | Verdict |
|---|---|
| A. A hostname-allowlist egress proxy (Squid) and an internal-only network for the agent | **Chosen.** It allows by name, so address rotation doesn't matter; it logs every connection; the agent needs no privileges. |
| B. An iptables IP allowlist in the agent container | Rejected: address rotation, fragile re-runs, shared CDN addresses, and it needs the `NET_ADMIN` capability. |
| C. Internet open, private ranges blocked | Rejected: exfiltration and second-stage downloads stay possible. |

## Architecture
```
 host (Windows, Docker Desktop)
 +- compose project "<project>-agent"
     +- network sbx-internal (internal: true, no route out)
     |    +- agent      non-root, no capabilities, no sudo, HTTPS_PROXY=http://proxy:3128
     |    +- database, cache, ... (the project's services, internal only)
     |    +- proxy      (also on sbx-egress)
     +- network sbx-egress (normal)
          +- proxy      Squid: CONNECT to allowlisted hostnames on port 443 only, every request logged to stdout
```

- The agent has no default route. Its only way out is `proxy:3128`.
- Squid allows `CONNECT` on port 443 only, to names in a base allowlist (Claude Code's hosts) plus the project's own list. It denies plain HTTP, IP-literal destinations and everything else. Caching, ICP, HTCP and SNMP are off.
- Base image `debian:trixie` pinned by digest, with `squid` pinned to the version Debian's security team maintains.

## Kit layout
```
proxy/Dockerfile, proxy/squid.conf, proxy/base-allowlist.txt
compose.sandbox.yml            the networks and the proxy service; a project includes it
scripts/install.ps1            copies the kit into <project>/.agent-sandbox/ with a VERSION stamp
scripts/sync-to-agent.ps1      fills the agent's work volume from the committed HEAD (git archive, no .git)
scripts/apply-patches.ps1      the owner's gate for applying the agent's patches
scripts/agent/                 baseline.sh, export-patches.sh, sandbox-check.sh (mounted read-only in the agent)
templates/incidents-README.md  a blameless incident template
```

Each project provides:
- `agent-sandbox.psd1` with `WorkVolume`, `OutDir` and `ProtectedPaths`;
- `agent-sandbox.allowlist.txt`, its extra hostnames;
- its own agent image (its toolchain), following the kit's conventions: non-root, `GIT_DIR` outside the work tree, the proxy variables;
- its own `compose.agent.yml`, which includes the kit's compose file.

## Verification: `sandbox-check.sh`
Run it on every start and keep its output. It fails if:
- the agent runs as root or holds effective capabilities;
- the agent has a default route (this is what keeps it off the local network and the internet);
- a direct HTTPS connection works, to the internet or to an allowlisted host;
- `host.docker.internal` is reachable;
- the proxy lets through an unlisted host, an IP literal, plain HTTP, or any URL in `SANDBOX_MUST_BLOCK`;
- any allowlisted host is unreachable through the proxy.

It also reports whether external names resolve from the agent, since that decides whether DNS exfiltration is possible.

Each tool the project uses (Claude Code, a package manager, Git, curl) should be tried once through the proxy and the result recorded.

## Known limits
- Domain fronting through a shared CDN is not covered.
- DNS-based exfiltration is possible if Docker's resolver answers external names on the internal network. `sandbox-check.sh` tells you which case applies.
- This is not a VM. The boundary is Docker Desktop's Linux VM plus namespaces.
- The owner's machine still runs Docker, so anything with access to Docker can read the agent's volumes.
