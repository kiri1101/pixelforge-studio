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

| INC-6 | 2026-11-27 | BuildKit flagged a public key fingerprint as a secret | S3 | open |
| INC-7 | 2026-11-27 | Every `compose.dev.yml` command fails without a Cloudflare tunnel token | S2 | open |
| INC-8 | 2026-11-27 | `make` isn't available on the owner's machine | S3 | resolved |

INC-1 to INC-5 are recorded in [`2026-11-26-agent-sandbox-network.md`](2026-11-26-agent-sandbox-network.md). INC-6 is in [`2026-11-27-dockerfile-secret-lint-warning.md`](2026-11-27-dockerfile-secret-lint-warning.md). INC-7 and INC-8 are in [`2026-11-27-owner-run-test-infra.md`](2026-11-27-owner-run-test-infra.md).
