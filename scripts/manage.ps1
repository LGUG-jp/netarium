[CmdletBinding()]
param([switch]$PlanOnly)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'deployment-common.ps1')
Assert-Administrator
$powerShell = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
$operations = [ordered]@{
    '1' = @('Install / IIS setup', 'setup-iis.ps1')
    '2' = @('Update', 'update.ps1')
    '3' = @('Backup', 'backup-full.ps1')
    '4' = @('Restore', 'restore-full.ps1')
    '5' = @('Uninstall', 'uninstall-iis.ps1')
}
while ($true) {
    Write-Host 'Netarium Management'
    if ($PlanOnly) { Write-Host 'Preview only: no operation will be applied.' }
    foreach ($number in $operations.Keys) { Write-Host "[$number] $($operations[$number][0])" }
    Write-Host '[0] Exit'
    $choice = Read-NetariumPrompt 'Select:'
    if ([string]::IsNullOrWhiteSpace($choice) -or $choice.Trim() -eq '0') { return }
    $choice = $choice.Trim()
    if (-not $operations.Contains($choice)) { Write-Host 'Choose a displayed operation number.'; continue }
    $operation = $operations[$choice]
    $arguments = @('-NoLogo', '-NoProfile', '-File', (Join-Path $PSScriptRoot $operation[1]))
    if ($PlanOnly) { $arguments += '-PlanOnly' }
    if ($choice -eq '5') {
        $remove = ([string](Read-NetariumPrompt 'Uninstall: [1] Keep data (default)  [2] Remove data  [0] Cancel')).Trim()
        if ($remove -eq '2') { $arguments += '-RemoveData' }
        elseif ($remove -and $remove -ne '1') { Write-NetariumOperationResult 'Uninstall' 'cancelled'; continue }
    }
    & $powerShell @arguments
    $code = $LASTEXITCODE
    if ($code -ne 0) { Write-Host "Result: $($operation[0]) failed (exit $code)." -ForegroundColor Red }
}
