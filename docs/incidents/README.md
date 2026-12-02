# Incident records

**Blameless reports** for anything that broke, blocked work, or weakened a safety property. Each report makes its lessons concrete as action items with owners. This follows the post-game review practice in `system-resilience-context.md`: run a post-mortem immediately after the incident, and turn every surprise into a tracked action item.

**Where to put them:** one file per incident (or per closely linked group), named `YYYY-MM-DD-<slug>.md`, using the template below.

**Severity:**
- **S1:** money, security or data integrity affected.
- **S2:** work blocked, or a safety property temporarily weakened.
- **S3:** a nuisance, with a workaround available.

## Template
```markdown
# INC-<n>: <title>
- Date: · Severity: · Status: open | resolved
- Detected by: · Resolved by:

## Summary
## Impact
## Timeline (UTC+1)
## Root cause
## Resolution
## Verification (commands and observed output)
## What went well / what didn't
## Action items (owner, status)
```

## Index
| ID | Date | Title | Severity | Status |
|---|---|---|---|---|
| INC-1 | 2026-11-26 | The firewall flushed Docker's DNS rules | S2 | resolved |
| INC-2 | 2026-11-26 | GitHub IP rotation blocked the plugin install | S2 | resolved |
| INC-3 | 2026-11-26 | Placeholder Git identity baked into the agent container | S2 | resolved |
| INC-4 | 2026-11-26 | A firewall re-run locked out the agent session | S2 | resolved |
| INC-5 | 2026-11-26 | Packagist unreachable: IP allowlisting can't follow a 3-second DNS TTL | S2 | resolved (replaced by the agent-sandbox kit) |

| INC-6 | 2026-11-27 | BuildKit flagged a public key fingerprint as a secret | S3 | resolved (Batch B, verified) |
| INC-7 | 2026-11-27 | Every `compose.dev.yml` command fails without a Cloudflare tunnel token | S2 | resolved (Batch B, verified) |
| INC-8 | 2026-11-27 | `make` isn't available on the owner's machine | S3 | resolved |
| INC-9 | 2026-11-27 | `make test-infra` silently tested a stale image | S2 | resolved (Batch C, verified) |
| INC-10 | 2026-11-27 | Web requests' operational logs never leave the container | S2 | resolved (Batch C, verified) |
| INC-11 | 2026-11-27 | A session outage exposed rollback tests that didn't prove rollback | S3 | resolved (Batch C) |
| INC-12 | 2026-11-27 | The test-first rule was bypassed in Task 8, and its "RED" evidence was hollow in Tasks 7 and 8 | S2 | resolved (Batch D) |
| INC-13 | 2026-11-27 | The orchestrator's reviews didn't enforce the rules it set for the agent | S2 | open (H1, H2, H4, H7 done) |
| INC-14 | 2026-11-29 | The recording plan assumed a Cloudflare domain the owner doesn't have | S2 | resolved (Quick Tunnel; recorded 2026-11-29) |
| INC-15 | 2026-11-29 | Three fixtures weren't recorded: a random 503 wasn't retried, and the rate burst was too slow | S3 | open (Batch D) |
| INC-16 | 2026-11-30 | Tests written during GREEN were committed without pasted RED, and a redaction was widened beyond the spec | S3 | open (Batch D resume) |
| INC-17 | 2026-11-30 | A test that kills a mutation survivor reached the RED gate after the code it covers | S3 | open (L2 remedy applied via PR #2) |
| INC-18 | 2026-12-01 | A mutation run checked nothing and still reported success | S3 | resolved |
| INC-19 | 2026-12-01 | Expected values invented during GREEN to kill mutation survivors | S3 | open |
| INC-20 | 2026-12-02 | A test without valid RED, prose in a docblock, and wrong model attribution | S3 | open |

INC-1 to INC-5 are recorded in [`2026-11-26-agent-sandbox-network.md`](2026-11-26-agent-sandbox-network.md). INC-6 is in [`2026-11-27-dockerfile-secret-lint-warning.md`](2026-11-27-dockerfile-secret-lint-warning.md). INC-7 and INC-8 are in [`2026-11-27-owner-run-test-infra.md`](2026-11-27-owner-run-test-infra.md). INC-9 and INC-10 are in [`2026-11-27-batch-b-owner-checks.md`](2026-11-27-batch-b-owner-checks.md). INC-11 is in [`2026-11-27-rollback-test-overclaimed.md`](2026-11-27-rollback-test-overclaimed.md), INC-12 in [`2026-11-27-test-first-rule-bypassed.md`](2026-11-27-test-first-rule-bypassed.md), and INC-13 in [`2026-11-27-orchestrator-review-missed-rule-breaches.md`](2026-11-27-orchestrator-review-missed-rule-breaches.md), with its evidence in [`evidence/`](evidence/). INC-14 is in [`2026-11-29-no-cloudflare-domain.md`](2026-11-29-no-cloudflare-domain.md), INC-15 in [`2026-11-29-recording-gaps.md`](2026-11-29-recording-gaps.md), INC-16 in [`2026-11-30-green-phase-tests-without-red.md`](2026-11-30-green-phase-tests-without-red.md), INC-17 in [`2026-11-30-mutation-test-after-feat.md`](2026-11-30-mutation-test-after-feat.md), INC-18 in [`2026-12-01-empty-mutation-run-passed.md`](2026-12-01-empty-mutation-run-passed.md), INC-19 in [`2026-12-01-invented-expected-values-in-green.md`](2026-12-01-invented-expected-values-in-green.md), and INC-20 in [`2026-12-02-hollow-red-docblock-attribution.md`](2026-12-02-hollow-red-docblock-attribution.md).
