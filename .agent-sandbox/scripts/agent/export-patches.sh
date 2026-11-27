#!/bin/bash
set -euo pipefail

base_sha=$(cat /workspace/.agent-base)
if [ -z "$(git rev-list base..HEAD)" ]; then
  echo "ERROR: no commits since base; nothing to export" >&2
  exit 1
fi

stamp=$(date -u +%Y%m%dT%H%M%SZ)
dest="/out/${stamp}-base-${base_sha:0:12}"
mkdir -p "$dest"
git format-patch base..HEAD -o "$dest" >/dev/null
echo "exported $(ls "$dest" | wc -l) patch(es) to $dest"
echo "owner: .\.agent-sandbox\scripts\apply-patches.ps1 -Batch $(basename "$dest")"
