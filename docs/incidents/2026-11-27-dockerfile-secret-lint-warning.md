# INC-6: BuildKit flagged a public key fingerprint as a secret
- **Date:** 2026-11-27 · **Severity:** S3 (a nuisance: the build finished, no secret was involved) · **Status:** resolved (Batch B patch `0001`, verified 2026-11-27)
- **Detected by:** the owner, on the first image build · **Resolved by:** the agent (Batch B), reviewed by the owner and Claude
- **Authors:** Claude (the owner's session), reviewed by the owner.

## Summary
The owner's first `docker build` of the Task 2 Dockerfile finished, with one warning:

```
1 warning found (use docker --debug to expand):
 - SecretsUsedInArgOrEnv: Do not use ARG or ENV instructions for sensitive data (ARG "NGINX_KEY_FINGERPRINT") (line 16)
```

The value is the fingerprint of nginx.org's **public** signing key (`573BFD6B…BD9BF62`). It's published so people can check the key against it, and it isn't sensitive. So the warning is a false positive. It still matters, because it would look exactly the same for a real secret.

## Impact
- None on security: no secret is in the image or its history.
- **The cost is noise.** A build that always prints one warning trains everyone to ignore warnings. The next one, about a real token passed as a build `ARG`, would read the same and get skipped.

## Timeline (UTC+1)
- 2026-11-27 00:44: the agent exports Batch A (patches `0001` and `0002`, which include the Dockerfile). The Dockerfile was reviewed twice in the agent's session (the spec and quality review, then the re-review) and once in the owner's session (Claude). None of the three reviews flagged the variable name.
- 2026-11-27 ~01:30: the owner applies the patches and runs the image build, an owner-run step, since the sandbox has no Docker. It finishes with the warning above.
- 2026-11-27 ~01:35: Claude identifies it as a false positive and proposes renaming the variable. The owner sends the change to the agent and asks for this record.

## Root cause
- **The check matches the variable's name, not its value.** BuildKit's `SecretsUsedInArgOrEnv` flags any `ARG` or `ENV` whose name contains words such as `KEY`, `TOKEN`, `SECRET` or `PASSWORD`. `NGINX_KEY_FINGERPRINT` contains `KEY`.
  - **Evidence:** the warning names the `ARG` itself (line 16) and doesn't refer to any use of its value.
- **Why it got through review:** the reviewers read for meaning. Each one correctly saw a public fingerprint and found nothing wrong. A rule based on names only shows up when the tool actually runs.
  - **Claude's own share:** Claude read the whole Dockerfile in the owner's review and didn't anticipate the warning.
- **Why the tool ran so late:** the sandbox has no Docker (Batch A finding F-A4). So BuildKit's checks first ran at the owner's build, after three reviews, rather than while the Dockerfile was being written.

## Resolution
**Planned, Batch B opening item for the agent:**
- **Rename the `ARG` to `NGINX_SIGNING_FPR`** in both places: the `ARG` (line 16) and the `gpg --show-keys … | grep` line that reads it.
- **Explicitly rejected:** `# check=skip=SecretsUsedInArgOrEnv`. It switches the check off for the whole Dockerfile, so a real secret added later would go unflagged. It's also a check-disabling directive, which the owner's rule leaves to humans only.

## Verification
Run by Claude on the owner's machine (Git Bash), with the Batch B patches applied on `6310b40`:
```
$ docker build --check .
Check complete, no warnings found.
exit: 0
$ docker build -q -t pixelforge:prod-local .
sha256:8e33f50ff3218e419882715241cf86091b3149922e69f3390f6a6a8ef0be7666   (exit 0)
```

## What went well / what didn't
- **Went well:**
  - The owner-run build step did its job.
  - We picked a fix that keeps the check on: a rename rather than a skip directive.
- **Didn't:**
  - Three reviews passed a name-based problem that only the tool can see.
  - The tool that sees it couldn't run where the Dockerfile was written.

## Lessons
1. **For rules that match patterns rather than meaning, run the tool instead of relying on review.** Reviewers judge meaning, and linters catch names and patterns. A Dockerfile counts as reviewed only once both have looked at it.
2. **Keep the warning count at zero, so a real warning stands out.** Fix false positives at their source (the name). Never silence the check.
3. **When the sandbox can't run a tool, add that tool's check to the owner-run checklist from the start.** Don't wait for the full build to run it by chance.

## Action items (owner, status)
| # | Action | Owner | Status |
|---|---|---|---|
| B1 | Rename `NGINX_KEY_FINGERPRINT` to `NGINX_SIGNING_FPR` (both uses), as Batch B's opening item | Agent | done (patch `0001`) |
| B2 | Verify B1 with `docker build --check .`: no warnings; paste the output above | Owner → Claude (C5) | done |
| B3 | Add Dockerfile skip directives (`# check=skip=…`, `# hadolint ignore=…`) to the plan's banned-directive list, so `forbid-directives.sh` (Task 18) fails on them | Claude (plan) → Agent (script) | plan updated; script pending Task 18 |
| B4 | Add a `docker build --check .` step to CI (Task 18) that **fails on any warning**. Confirm that the exit code is non-zero on a warning. If it isn't, enforce it with `# check=error=true`, which tightens the checks rather than disabling them | Claude (plan) → Agent (workflow) | plan updated; workflow pending Task 18 |
| B5 | Add `docker build --check .` to the owner-run checklist for every batch that changes the Dockerfile | Claude (plan) | done |
