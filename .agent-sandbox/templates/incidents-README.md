# Incident records

**Blameless reports** for anything that broke, blocked work, or weakened a safety property. Each report turns its lessons into action items with owners.

**Where to put them:** one file per incident (or group), named `YYYY-MM-DD-<slug>.md`.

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
## Timeline
## Root cause (with evidence)
## Resolution
## Verification (commands and observed output)
## What went well / what didn't
## Action items (owner, status)
```

## Index
| ID | Date | Title | Severity | Status |
|---|---|---|---|---|
