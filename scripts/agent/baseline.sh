#!/bin/bash
set -euo pipefail

if [ ! -f /workspace/.agent-base ]; then
  echo "ERROR: /workspace/.agent-base missing; the owner must run sync-to-agent.ps1 first" >&2
  exit 1
fi

if [ ! -d "$GIT_DIR" ]; then
  git init -q -b main
fi

mkdir -p "$GIT_DIR/info"
grep -qx '.agent-base' "$GIT_DIR/info/exclude" 2>/dev/null || echo '.agent-base' >> "$GIT_DIR/info/exclude"

git add -A
git commit -q --allow-empty -m "base $(cat /workspace/.agent-base)"
git tag -f base >/dev/null
echo "baseline at $(git rev-parse --short HEAD) for owner commit $(cat /workspace/.agent-base)"
