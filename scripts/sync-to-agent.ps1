param([switch]$Force)

$ErrorActionPreference = 'Stop'
$AlpineImage = 'alpine:3.24.4@sha256:f59abe656b692d901e184be3445e084786602108599d2a51d229c0f5a48c71bf'

if (-not $Force) {
    throw 'This replaces the agent working copy with the current committed HEAD. Export the agent''s patches first, then re-run with -Force.'
}

$repo = Split-Path -Parent $PSScriptRoot
if (git -C $repo status --porcelain) {
    throw 'The repository has uncommitted changes. Commit or stash them before syncing.'
}

$base = (git -C $repo rev-parse HEAD).Trim()
$archive = Join-Path $env:TEMP "pf-agent-sync-$base.tar"
git -C $repo archive --format=tar -o $archive HEAD

docker volume create pf-agent-work | Out-Null
docker run --rm `
    -v pf-agent-work:/workspace `
    -v "${archive}:/sync.tar:ro" `
    $AlpineImage `
    sh -c "find /workspace -mindepth 1 -delete && tar -xf /sync.tar -C /workspace && printf '%s' '$base' > /workspace/.agent-base && chown -R 1000:1000 /workspace"

Remove-Item $archive
Write-Output "Synced $base into volume pf-agent-work (no .git). In the agent container, run: bash scripts/agent/baseline.sh"
