# agent-sandbox: runbook

How to set up and run a coding agent inside the sandbox on any project. Design: [`design.md`](design.md).

## What the sandbox guarantees, and how each guarantee is checked
| Guarantee | Mechanism | Checked by `sandbox-check.sh` |
|---|---|---|
| No route to the internet, the host or the LAN | The agent sits **only** on the `internal: true` network `sbx-internal` | `no default route`; direct HTTPS blocked; `host.docker.internal` blocked |
| Outbound access only to allowlisted **hostnames** | Squid accepts `CONNECT` on :443 only, with a `dstdomain -n` allowlist (base + project). It denies IP literals and plain HTTP, and logs every request to stdout. | unlisted host blocked; IP literal blocked; plain HTTP blocked; every allowlisted host reachable; `SANDBOX_MUST_BLOCK` URLs blocked |
| No privileges | `cap_drop: ALL`, `no-new-privileges`, non-root user, no `sudo` | not root; no effective capabilities |
| No `.git` in the working copy; work returns as patches | The working copy is a named volume filled by `git archive`; the agent's Git directory lives in a separate volume; patches go to `OutDir` | (owner gate: `apply-patches.ps1`) |
| The agent can't tamper with the checks or its tools | `/sandbox/bin` (the check, baseline and export scripts) and the allowlists are **read-only bind mounts** from the owner's repository | not checked by the script |
| The agent can't change the sandbox unnoticed | `apply-patches.ps1` refuses patches to `.agent-sandbox/`, `agent-sandbox.psd1`, `agent-sandbox.allowlist.txt`, `.github/` and the project's `ProtectedPaths` unless you pass `-AllowSandboxChanges`. It always refuses Git metadata and hooks, and rejects any patch not authored with your Git email. It applies the patches in a temporary worktree first and asks Git which files each commit changes, so moved, empty, binary and oddly named files count too. | `tests/apply-patches.tests.ps1` in the kit's repository |

**Known limits:** domain fronting through a shared CDN. DNS-based exfiltration, if Docker's resolver answers external names on the internal network: `sandbox-check.sh` reports which case applies.

## Adding the kit to a project
1. `.\scripts\install.ps1 -Project <path>` copies the kit into `<project>\.agent-sandbox\`, with a `VERSION` file.
2. In the project, create:
   - `agent-sandbox.psd1`: `WorkVolume`, `OutDir`, `ProtectedPaths`;
   - `agent-sandbox.allowlist.txt`: the project's extra hostnames, one per line;
   - `compose.agent.yml`: `include: [.agent-sandbox/compose.sandbox.yml]`, plus the agent service.
3. **The agent service must:**
   - join **only** `sbx-internal`;
   - set the proxy variables (`HTTPS_PROXY`/`https_proxy`/`HTTP_PROXY`/`http_proxy` = `http://proxy:3128`, and `NO_PROXY` for the internal services);
   - use `cap_drop: ALL` and `no-new-privileges:true`;
   - run as a non-root user;
   - set `GIT_DIR` outside the work tree;
   - mount `/sandbox/bin`, `/sandbox/base-allowlist.txt` and `/sandbox/project-allowlist.txt` read-only.
   
   Any database or cache services also join only `sbx-internal`.
4. Set your Git identity once, from your own Git config:
   ```powershell
   [Environment]::SetEnvironmentVariable('AGENT_GIT_NAME',  (git config user.name),  'User')
   [Environment]::SetEnvironmentVariable('AGENT_GIT_EMAIL', (git config user.email), 'User')
   ```

## Start and check
```powershell
docker compose -f compose.agent.yml up -d --build
docker compose -f compose.agent.yml exec agent bash /sandbox/bin/sandbox-check.sh
.\.agent-sandbox\scripts\sync-to-agent.ps1 -Force
docker compose -f compose.agent.yml exec agent bash /sandbox/bin/baseline.sh
docker compose -f compose.agent.yml exec -it agent claude --add-dir /spec --add-dir /out
```
**`sandbox-check` must end with `sandbox-check: ok`.** Watch the proxy's log with:
```powershell
docker compose -f compose.agent.yml logs -f proxy
```

## Each batch
1. **Agent:** `bash /sandbox/bin/export-patches.sh`
2. **Owner:** read the patches, then run `.\.agent-sandbox\scripts\apply-patches.ps1 -Batch <batch>`, push, open the pull request.
   The script stops if your repository has uncommitted changes to tracked files.
3. **After the merge:** `sync-to-agent.ps1 -Force`, then `baseline.sh`.

## Adding a hostname
Edit `agent-sandbox.allowlist.txt`, commit, then restart the proxy:
```powershell
docker compose -f compose.agent.yml restart proxy
```
**Every addition is a decision:** record why in the commit message.
