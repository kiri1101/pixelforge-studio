# Agent sandbox (Pixelforge)

This project uses the reusable **agent-sandbox** kit, vendored at `.agent-sandbox/` (its version is in `.agent-sandbox/VERSION`).
- **Full runbook and guarantees:** [`.agent-sandbox/docs/runbook.md`](../.agent-sandbox/docs/runbook.md).
- **Design:** [`.agent-sandbox/docs/design.md`](../.agent-sandbox/docs/design.md).
- **History of the previous firewall approach and why it was replaced:** [`docs/incidents/`](incidents/).

## Project specifics
| Item | Value |
|---|---|
| Compose file | `compose.agent.yml` (includes `.agent-sandbox/compose.sandbox.yml`) |
| Agent image | `.devcontainer/Dockerfile`: PHP 8.5.13, Node 26.13.1, Composer 2.11.3, Xdebug 3.5.3, phpredis 6.3.0, Claude Code 2.1.323; non-root `agent` |
| Extra allowed hostnames | `agent-sandbox.allowlist.txt` (GitHub API, codeload and objects; Packagist) |
| Always-blocked check | `SANDBOX_MUST_BLOCK=https://pixelforge.promptedit.dev` |
| Work volume / patch output | `pf-agent-work` / `D:\pixelforge-work\out` (`agent-sandbox.psd1`) |
| Read-only design documents | `/spec` = `D:\Freelance\pixelforge\docs` |
| Internal services | `postgres` (18.7), `valkey` (8.1.12, `noeviction`), on `sbx-internal` only |

## Daily commands (PowerShell, in this folder)
```powershell
docker compose -f compose.agent.yml up -d --build
docker compose -f compose.agent.yml exec agent bash /sandbox/bin/sandbox-check.sh
.\.agent-sandbox\scripts\sync-to-agent.ps1 -Force
docker compose -f compose.agent.yml exec agent bash /sandbox/bin/baseline.sh
docker compose -f compose.agent.yml exec -it agent claude --add-dir /spec --add-dir /out
```
**Each batch:**
1. In the agent, run `bash /sandbox/bin/export-patches.sh`.
2. Read the patches, then run `.\.agent-sandbox\scripts\apply-patches.ps1 -Batch <batch>`.
