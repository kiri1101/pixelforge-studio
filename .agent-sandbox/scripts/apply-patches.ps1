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

if (git -C $repo status --porcelain --untracked-files=no) {
    throw 'The repository has uncommitted changes. Commit them before applying patches.'
}

function ConvertTo-Pathspec([string]$Path) {
    $clean = $Path.Replace('\', '/')
    if ($clean.EndsWith('/')) {
        return ':(top,icase,literal)' + $clean.TrimEnd('/')
    }
    return ':(top,icase)' + ($clean -replace '([*?\[\]])', '\$1') + '*'
}

function Get-ChangedPath([string]$Commit, [string[]]$Pathspec) {
    $names = git -C $inspect diff-tree -r --no-renames --no-commit-id --name-only $Commit -- @Pathspec
    if ($LASTEXITCODE -ne 0) { throw "Could not list the files changed by $Commit. Refusing." }
    return $names
}

$hooks = @('.git/', '.githooks/', '.husky/') | ForEach-Object { ConvertTo-Pathspec $_ }
$protected = @('.agent-sandbox/', 'agent-sandbox.psd1', 'agent-sandbox.allowlist.txt', '.github/') + @($config.ProtectedPaths) |
    Where-Object { $_ } | ForEach-Object { ConvertTo-Pathspec $_ }
$ownerEmail = (git -C $repo config user.email).Trim()
$inspect = Join-Path ([IO.Path]::GetTempPath()) ('agent-sandbox-inspect-' + [guid]::NewGuid().ToString('N'))
$noHooks = "core.hooksPath=$inspect-no-hooks"

try {
    git -C $repo -c $noHooks worktree add -q --detach $inspect $head
    if ($LASTEXITCODE -ne 0) { throw 'Could not create a temporary worktree to inspect the patches. Refusing.' }
    git -C $inspect -c $noHooks am -q --no-gpg-sign @($patches.FullName)
    if ($LASTEXITCODE -ne 0) { throw "The patches do not apply cleanly on $head. Refusing." }
    $tree = git -C $inspect rev-parse 'HEAD^{tree}'
    $commits = @(git -C $inspect rev-list --reverse "$head..HEAD")
    if ($commits.Count -eq 0) { throw 'The patches contain no commits. Refusing.' }

    $all = @($commits | ForEach-Object { Get-ChangedPath $_ @(':(top)') } | Sort-Object -Unique)
    $shortNames = @($all | Where-Object { $_ -match '~[0-9]' })
    if ($shortNames) {
        throw "These paths look like Windows short names, which can point at a protected file. Refusing.`n$($shortNames -join "`n")"
    }
    $forbidden = @($commits | ForEach-Object { Get-ChangedPath $_ $hooks } | Sort-Object -Unique)
    if ($forbidden) {
        throw "These patches touch Git metadata or hook paths. Refusing.`n$($forbidden -join "`n")"
    }
    $sandbox = @($commits | ForEach-Object { Get-ChangedPath $_ $protected } | Sort-Object -Unique)
    if ($sandbox -and -not $AllowSandboxChanges) {
        throw "These patches change the sandbox, its configuration or CI, which needs your explicit review:`n$($sandbox -join "`n")`nRe-run with -AllowSandboxChanges after reading them."
    }
    $badAuthors = @(git -C $inspect log --format='%h %ae' "$head..HEAD" | Where-Object { ($_ -split ' ', 2)[1] -ne $ownerEmail })
    if ($badAuthors) {
        throw "These patches are not authored with your Git email <$ownerEmail>:`n$($badAuthors -join "`n")`nFix the agent container's identity and re-export."
    }
}
finally {
    if (Test-Path $inspect) { git -C $repo worktree remove --force $inspect }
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
if ($LASTEXITCODE -ne 0) {
    git -C $repo am --abort
    throw 'Git could not apply the patches. Nothing was applied.'
}
if ((git -C $repo rev-parse 'HEAD^{tree}') -ne $tree) {
    throw "The result differs from what was inspected. Do not push it. Go back with: git -C `"$repo`" reset --hard $head"
}
Write-Output "Applied $($patches.Count) patch(es). Review with: git -C `"$repo`" log --stat $head..HEAD"
