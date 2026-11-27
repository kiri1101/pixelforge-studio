param(
    [Parameter(Mandatory)][string]$Batch,
    [switch]$AllowSandboxChanges
)

$ErrorActionPreference = 'Stop'
$kit = Split-Path -Parent $PSScriptRoot
$repo = Split-Path -Parent $kit
$config = Import-PowerShellDataFile (Join-Path $repo 'agent-sandbox.psd1')
if (-not $config.OutDir) { throw 'agent-sandbox.psd1 must define OutDir.' }
$dir = Join-Path $config.OutDir $Batch

$patches = @(Get-ChildItem -Path $dir -Filter '*.patch' | Sort-Object Name)
if ($patches.Count -eq 0) {
    throw "No patches found in $dir"
}

$baseShort = ($Batch -split '-base-')[-1]
$head = (git -C $repo rev-parse HEAD).Trim()
if (-not $head.StartsWith($baseShort)) {
    throw "These patches were made on $baseShort but the repository is at $head."
}

$forbidden = $patches | Select-String -Pattern '^(\+\+\+|---) [ab]/(\.git/|\.githooks/|\.husky/)'
if ($forbidden) {
    throw "A patch touches Git metadata or hook paths. Refusing. Inspect: $($forbidden[0].Path)"
}

$protected = @('.agent-sandbox/', 'agent-sandbox.psd1', 'agent-sandbox.allowlist.txt', '.github/') + @($config.ProtectedPaths)
$escaped = ($protected | Where-Object { $_ } | ForEach-Object { [regex]::Escape($_) }) -join '|'
$sandboxPattern = "^(\+\+\+|---) [ab]/($escaped)"
$sandbox = $patches | Select-String -Pattern $sandboxPattern
if ($sandbox -and -not $AllowSandboxChanges) {
    $files = ($sandbox | ForEach-Object { $_.Line }) | Sort-Object -Unique
    throw ("These patches change the sandbox, its configuration or CI, which needs your explicit review:`n" + ($files -join "`n") + "`nRe-run with -AllowSandboxChanges after reading them.")
}

$ownerEmail = (git -C $repo config user.email).Trim()
$badAuthors = $patches | Select-String -Pattern '^From: ' | Where-Object { $_.Line -notmatch [regex]::Escape("<$ownerEmail>") }
if ($badAuthors) {
    $lines = ($badAuthors | ForEach-Object { "$($_.Filename): $($_.Line)" }) -join "`n"
    throw "These patches are not authored with your Git email <$ownerEmail>:`n$lines`nFix the agent container's identity and re-export."
}

foreach ($patch in $patches) {
    Write-Output "=== $($patch.Name)"
    git -C $repo apply --stat --summary $patch.FullName
}

$answer = Read-Host 'Have you read every patch above in full? Type APPLY to apply them'
if ($answer -ne 'APPLY') {
    throw 'Aborted. Nothing was applied.'
}

git -C $repo am --3way @($patches.FullName)
Write-Output "Applied $($patches.Count) patch(es). Review with: git -C `"$repo`" log --stat $head..HEAD"
