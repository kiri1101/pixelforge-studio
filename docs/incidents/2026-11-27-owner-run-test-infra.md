# Incidents 2026-11-27: running `make test-infra` on the owner's machine (INC-7, INC-8)
- **Context:** the owner-run checks for Batch A (Task 2), on Windows 10 with PowerShell 5.1 and Docker Desktop.
- **Authors:** Claude (the owner's session), reviewed by the owner.
- **Blameless format:** the aim is the mechanism, not the person.

---

## INC-7: Every `compose.dev.yml` command fails without a Cloudflare tunnel token
- **Severity:** S2 (it blocked the owner-run tests; `make up`, `make test` and `make test-infra` all hit it) · **Status:** resolved (Batch B patch `0002`, verified 2026-11-27)

**Verification of the fix** (Claude, owner's machine, Git Bash, `CLOUDFLARE_TUNNEL_TOKEN` unset, Batch B applied):
```
$ docker compose -f compose.dev.yml config --quiet                         → exit 0
$ docker compose -f compose.dev.yml -f compose.tunnel.yml config --quiet   → exit 1:
  required variable CLOUDFLARE_TUNNEL_TOKEN is missing a value: set CLOUDFLARE_TUNNEL_TOKEN
$ make test-infra   (after rebuilding pixelforge-dev:local; see INC-9)
  PASS Tests\Infra\NginxRoutingTest — 4 passed (7 assertions), 0 warnings; exit 0
```
The `.env` warning finding (C3) is also fixed: the infra tests no longer boot the app.
- **Detected by:** Claude, running the `test-infra` steps for the owner · **Workaround by:** Claude

**Summary.** The first compose command failed before doing anything:
```
error while interpolating services.tunnel.environment.TUNNEL_TOKEN: required variable CLOUDFLARE_TUNNEL_TOKEN is missing a value: set CLOUDFLARE_TUNNEL_TOKEN
```

**Root cause.**
- `compose.dev.yml` declares `TUNNEL_TOKEN: ${CLOUDFLARE_TUNNEL_TOKEN:?set CLOUDFLARE_TUNNEL_TOKEN}` on the `tunnel` service. That service is behind `profiles: [tunnel]`.
- **Docker Compose interpolates variables in the whole file before it applies profiles.** So a `:?` (required) variable on a profiled service is required for *every* command, even when that service never starts.
- **Why it wasn't caught:**
  - The sandbox has no Docker, so no compose command ran before the owner's.
  - Claude read `compose.dev.yml` in full during the owner's review and missed it.
  - The agent's reviews passed it too.

**Workaround (this run only).** A placeholder in the current PowerShell session: `$env:CLOUDFLARE_TUNNEL_TOKEN='unused-profile-inactive'`. The `tunnel` service didn't start, since its profile wasn't active. Nothing was written to a file.

**Fix (owner decision, 27 Nov; to be implemented by the agent in Batch B, specified in the plan):** move the `tunnel` service into its own file, `compose.tunnel.yml`, and keep the `:?` there. **The same change pins cloudflared by digest**, a second defect found while answering the owner's question about the token: the image was `cloudflare/cloudflared:2026.11.0` with no digest, against the spec's version policy. Claude resolved the index digest (`sha256:b94b96ed…f344`) and recorded it in `docs/versions.md`. Then the token is required exactly when the tunnel is used, and never otherwise.
- **Rejected:** switching to `${CLOUDFLARE_TUNNEL_TOKEN:-}` also works, but loses the clear early error: cloudflared would start with an empty token and fail later, with a vaguer message.

**Verification of the tests themselves** (with the workaround):
```
docker compose -f compose.dev.yml run -d --name pixelforge-infra --entrypoint supervisord app -n -c /etc/supervisord.conf
  → dev image built; migrate (pf_owner) Exited (0); pixelforge-infra Up (healthy)
docker exec pixelforge-infra vendor/bin/pest --group=infra
  → 4 tests, 7 assertions, 0 failures, 4 warnings; exit 0
```

**A finding from the same run (a defect, not an incident).** Each test raises the same PHP warning:
```
file_get_contents(/var/www/html/.env): Failed to open stream: No such file or directory
  at vendor/vlucas/phpdotenv/src/Store/File/Reader.php:73
```
- The image correctly has no `.env`, because `.dockerignore` excludes it and configuration comes from the container's environment.
- **The warning still matters:** like INC-6, a test run that always warns trains everyone to ignore warnings.
- **For the agent in Batch B:** find out why a warning suppressed with `@` still reaches PHPUnit here, and make the run warning-free without adding a `.env` to the image and without any check-disabling directive.

---

## INC-8: `make` isn't available on the owner's machine
- **Severity:** S3 (a nuisance; the Docker commands behind each target work directly) · **Status:** resolved 2026-11-27 (option 1)
- **Detected by:** the owner (`make : The term 'make' is not recognized…`)

**Summary.** The plan makes `make` the interface for every owner-run step (`make up`, `make test`, `make test-infra`, `make record`, `make measure-image`). Windows has no `make`, and PowerShell 5.1 reported a missing command. **The owner first read this as a failed build.** The build had in fact finished earlier.

**Root cause.**
- The plan assumed a POSIX tool on the owner's machine without checking it.
- **Claude's share:** when handing over the checks, Claude wrote "on Windows this needs a `make`, from WSL or Git Bash with make installed", as an aside. It didn't check whether that `make` existed or give the PowerShell equivalent. The aside wasn't enough to prevent the confusion.

**Options (owner decision):**
1. **Install GNU make** (for example `winget install ezwinports.make`) and run the targets from Git Bash. The Makefile's recipes use POSIX shell (`status=$$?`, `sleep`), so they need a POSIX shell, not PowerShell.
2. **Have the agent add `scripts/dev.ps1`,** with the same targets for PowerShell. That means two entry points to keep in step.
3. **Run the Docker commands directly,** with Claude providing them each time. This works, but it's slower and easy to get wrong.

Claude recommends option 1: one entry point, the same one CI and the agent use.

**Resolution (owner chose option 1).** Claude installed GNU make 4.4.1 with `winget install --id ezwinports.make --exact --version 4.4.1` (`Successfully verified installer hash`). winget added the package's `bin` folder to the user `PATH`, so new terminals find it.
- **Run the targets from Git Bash, not PowerShell:** the recipes are POSIX shell.

**Verification** (Git Bash, from the repository; the INC-7 placeholder token was still needed, because the INC-7 fix hasn't landed yet):
```
$ make --version
GNU Make 4.4.1
$ CLOUDFLARE_TUNNEL_TOKEN=unused-profile-inactive make test-infra
  → Tests: 4 warnings (7 assertions); make exit: 0; the pixelforge-infra container removed
```

---

## Lessons
1. **Run each owner-run step once, the way the owner will, before handing it over** (INC-7, INC-8). "Owner-run" means it hasn't been run anywhere. Claude can run the Docker steps on the owner's machine to try them before handing them over.
2. **Compose interpolates the whole file before applying profiles.** Don't put a required (`:?`) variable on an optional service.
3. **Warning-free means warning-free in every runner,** not only where the agent can run things (INC-6 and the `.env` finding).

## Action items
| # | Action | Owner | Status |
|---|---|---|---|
| C1 | Decide the INC-7 fix | Owner | done: `compose.tunnel.yml` (27 Nov) |
| C2 | Implement C1 in Batch B, with cloudflared pinned by digest (plan: "Batch B opening item … INC-7") | Agent | done (patch `0002`), verified |
| C3 | Make the `infra` test run warning-free (the `.env` finding), with no directive and no `.env` in the image | Agent | done (patch `0002`), verified |
| C4 | Decide how owner-run targets run on Windows | Owner | done: option 1, GNU make from Git Bash |
| C4a | Install and verify GNU make 4.4.1 | Claude | done |
| C5 | Before handing over an owner-run step, run it on the owner's machine | Claude | adopted 2026-11-27 |
