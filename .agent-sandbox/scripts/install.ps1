param([Parameter(Mandatory)][string]$Project)

$ErrorActionPreference = 'Stop'
$kit = Split-Path -Parent $PSScriptRoot
$target = Join-Path (Resolve-Path $Project) '.agent-sandbox'

if (git -C $kit status --porcelain) {
    throw 'The agent-sandbox kit has uncommitted changes. Commit them first so the installed version is traceable.'
}
$version = (git -C $kit rev-parse HEAD).Trim()

if (Test-Path $target) {
    Remove-Item -Recurse -Force $target
}
New-Item -ItemType Directory -Path $target | Out-Null
foreach ($item in 'proxy', 'scripts', 'compose.sandbox.yml', 'templates', 'docs') {
    Copy-Item -Recurse (Join-Path $kit $item) $target
}
Set-Content -Path (Join-Path $target 'VERSION') -Value $version -NoNewline -Encoding ascii

Write-Output "Installed agent-sandbox $version into $target"
