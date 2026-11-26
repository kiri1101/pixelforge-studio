# Agent sandbox: runbook

How the sandboxed agent works on this repository, and how its work comes back. Design: `D:\Freelance\pixelforge\docs\superpowers\specs\2026-11-26-pixelforge-studio-design.md` §13.3.

## What the sandbox guarantees
| Property | How |
|---|---|
| The agent can't run code on the owner's machine through Git | Its working copy (volume `pf-agent-work`) has **no `.git`**. Its own Git directory lives in the volume `pf-agent-git`, never on the host. Its work returns only as patch files. |
| It can't read client projects, `.env` files, `.ssh` or credentials | It only has the volumes above, `/spec` (read-only) and `/out` (patch output). There's no `docker.sock` and no host home directory. |
| It can't reach Pixelforge, the LAN or the host | The firewall (`.devcontainer/init-firewall.sh`) defaults to DROP, allows HTTPS only to an allowlist, and has **no TCP 22, no host network, no `host.docker.internal`**. Its self-test fails the start if Pixelforge or example.com is reachable. |
| It holds no real secrets | `PIXELFORGE_FAKE=true`, and its database and Valkey are local to the sandbox, with throwaway passwords |
| It can't weaken its own sandbox unnoticed | `apply-patches.ps1` **refuses** patches touching `.devcontainer/`, `compose.agent.yml`, `scripts/` (sandbox scripts) or `.github/` unless you pass `-AllowSandboxChanges` after reading them. It always refuses Git metadata or hook paths. |

**Known limits, stated honestly:**
- **The allowlist works on IP addresses.** Hosts sharing a CDN address could be reached through an allowed IP. The self-test fails if Pixelforge is reachable that way.
- **DNS queries go to Docker's resolver**, so DNS-based exfiltration isn't blocked.
- **The agent's own Claude login is inside the container**, as Anthropic's documentation warns.

## First start
1. Set your Git identity for the agent's commits. These are **your** name and GitHub email, so the contribution graph credits you:
   ```powershell
   $env:AGENT_GIT_NAME = '<your name>'
   $env:AGENT_GIT_EMAIL = '<your GitHub email>'
   ```
2. Commit this repository, then fill the working copy:
   ```powershell
   .\scripts\sync-to-agent.ps1 -Force
   ```
3. Build and start the sandbox, run the firewall (it must print `firewall ok`), and take the baseline:
   ```powershell
   docker compose -f compose.agent.yml up -d --build
   docker compose -f compose.agent.yml exec agent sudo /usr/local/bin/init-firewall.sh
   docker compose -f compose.agent.yml exec agent bash scripts/agent/baseline.sh
   ```
4. Start Claude Code inside the sandbox, then paste the handoff prompt:
   ```powershell
   docker compose -f compose.agent.yml exec -it agent claude --add-dir /spec --add-dir /out
   ```

## Each batch
1. **Agent** (inside): `bash scripts/agent/export-patches.sh` prints the batch folder name.
2. **Owner:** read every patch in `D:\pixelforge-work\out\<batch>\`, then:
   ```powershell
   .\scripts\apply-patches.ps1 -Batch <batch>
   git push
   ```
   Then open the pull request and review it on GitHub.
3. **Owner:** after the merge, re-sync and re-baseline (`sync-to-agent.ps1 -Force`, then `baseline.sh` inside).

## Checks before trusting the sandbox (Task 1b, step 2)
```powershell
docker compose -f compose.agent.yml config
```
Confirm there's no `docker.sock`, `.ssh` or `.git` mount, and that the user is `agent`. Then:
```powershell
docker compose -f compose.agent.yml exec agent id
docker compose -f compose.agent.yml exec agent sudo -l
```
- `id` must not show uid 0.
- `sudo -l` may list **only** `/usr/local/bin/init-firewall.sh`.
