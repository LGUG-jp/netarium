$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$scratch = Join-Path ([IO.Path]::GetTempPath()) ('netarium-manage-' + [Guid]::NewGuid())
try {
    New-Item -ItemType Directory -Path $scratch | Out-Null
    Copy-Item -LiteralPath (Join-Path $repo 'scripts/manage.ps1') -Destination $scratch
    $common = Join-Path $scratch 'deployment-common.ps1'
    Copy-Item -LiteralPath (Join-Path $repo 'scripts/deployment-common.ps1') -Destination $common
    'function Assert-Administrator {}' | Add-Content -LiteralPath $common -Encoding ASCII
    foreach ($file in @('setup-iis.ps1','update.ps1','backup-full.ps1','restore-full.ps1','uninstall-iis.ps1')) {
        @'
param([switch]$PlanOnly, [switch]$RemoveData)
$name = Split-Path -Leaf $PSCommandPath
Add-Content -LiteralPath (Join-Path $PSScriptRoot 'calls') -Value "${name}:$($PlanOnly.IsPresent):$($RemoveData.IsPresent)"
if ($name -eq 'update.ps1') { exit 17 }
if ($name -eq 'restore-full.ps1') { Write-Host 'Restore cancelled.' }
exit 0
'@ | Set-Content -LiteralPath (Join-Path $scratch $file) -Encoding ASCII
    }
    $answers = [Collections.Generic.Queue[string]]::new()
    function Read-Host($Prompt) { $answers.Dequeue() }
    foreach ($answer in @('x','1','2','3','4','5','0','5','','5',' 2 ','0')) { $answers.Enqueue($answer) }
    $output = (& (Join-Path $scratch 'manage.ps1') -PlanOnly 6>&1) -join "`n"
    $calls = (Get-Content -LiteralPath (Join-Path $scratch 'calls')) -join '|'
    if ($calls -ne 'setup-iis.ps1:True:False|update.ps1:True:False|backup-full.ps1:True:False|restore-full.ps1:True:False|uninstall-iis.ps1:True:False|uninstall-iis.ps1:True:True' -or
        -not $output.Contains('Update failed (exit 17).') -or -not $output.Contains('Uninstall cancelled.') -or
        $output.Contains('returned exit 0')) {
        throw "Unexpected management dispatch: $calls`n$output"
    }
    Write-Host 'PASS: five child operations, preview forwarding, failure recovery and uninstall choices.'
} finally {
    if (Test-Path -LiteralPath $scratch) { Remove-Item -LiteralPath $scratch -Recurse -Force }
}
