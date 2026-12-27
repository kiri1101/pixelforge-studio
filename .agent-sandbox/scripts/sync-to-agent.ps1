param([switch]$Force)

$ErrorActionPreference = 'Stop'
$AlpineImage = 'alpine:3.25.1@sha256:deacde40308b959536d03736c06b3d40e090189155a25fe244ec5c606cf9dc2e'

$kit = Split-Path -Parent $PSScriptRoot
$repo = Split-Path -Parent $kit
$config = Import-PowerShellDataFile (Join-Path $repo 'agent-sandbox.psd1')
$volume = $config.WorkVolume
if (-not $volume) { throw 'agent-sandbox.psd1 must define WorkVolume.' }

if (-not $Force) {
    throw 'This replaces the agent working copy with the current committed HEAD. Export the agent''s patches first, then re-run with -Force.'
}
if (git -C $repo status --porcelain) {
    throw 'The repository has uncommitted changes. Commit or stash them before syncing.'
}

$base = (git -C $repo rev-parse HEAD).Trim()
$archive = Join-Path $env:TEMP "agent-sandbox-sync-$base.tar"
git -C $repo archive --format=tar -o $archive HEAD

docker volume create $volume | Out-Null
docker run --rm `
    -v "${volume}:/workspace" `
    -v "${archive}:/sync.tar:ro" `
    $AlpineImage `
    sh -c "find /workspace -mindepth 1 -delete && tar -xf /sync.tar -C /workspace && printf '%s' '$base' > /workspace/.agent-base && chown -R 1000:1000 /workspace"

Remove-Item $archive
Write-Output "Synced $base into volume $volume (no .git). In the agent container, run: bash /sandbox/bin/baseline.sh"
