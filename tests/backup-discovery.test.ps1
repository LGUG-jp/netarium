$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$scratch = Join-Path ([IO.Path]::GetTempPath()) ('netarium-backup-plan-' + [guid]::NewGuid())
New-Item -ItemType Directory -Path $scratch | Out-Null

function Assert-Fails {
    param([scriptblock]$Action, [string]$Pattern)
    $failure = $null
    try { & $Action | Out-Null } catch { $failure = $_.Exception.Message }
    if (-not $failure -or $failure -notlike $Pattern) {
        throw "Expected failure matching '$Pattern', got '$failure'."
    }
}

try {
    foreach ($file in @('backup-full.ps1', 'restore-full.ps1', 'full-backup-common.ps1')) {
        Copy-Item -LiteralPath (Join-Path $repo "scripts/$file") -Destination $scratch
    }
    $installMock = Join-Path $scratch 'app'
    $backupsMock = $installMock + '-backups'
    $otherPublic = Join-Path $scratch '%NETARIUM_DISC_LITERAL_DIR%\public'
    $phpMockDir = Join-Path $scratch 'php'
    New-Item -ItemType Directory -Path (Join-Path $installMock 'public'), $phpMockDir, $otherPublic -Force | Out-Null
    $phpCli = Join-Path $phpMockDir 'php.exe'
    $otherPhpCli = Join-Path $phpMockDir 'other-php.exe'
    [IO.File]::WriteAllText($phpCli, '')
    [IO.File]::WriteAllText($otherPhpCli, '')
    $zip1 = Join-Path $backupsMock 'first.zip'
    $zip2 = Join-Path $backupsMock 'second.zip'

    $mockCommon = @'
function Assert-Administrator {}
function Assert-WebAdministration {}
function Get-Service($Name, $ErrorAction) {
    $status = if ($Name -eq 'WAS' -and $env:NETARIUM_DISC_WAS) { $env:NETARIUM_DISC_WAS } else { 'Running' }
    return @{ Status = $status }
}
function Get-Website($ErrorAction) {
    $root = $env:NETARIUM_DISC_ROOT
    return @(
        [pscustomobject]@{ Name = 'Inventory'; ApplicationPool = 'InventoryPool'; PhysicalPath = (Join-Path $root 'public') },
        [pscustomobject]@{ Name = 'Other'; ApplicationPool = 'OtherPool'; PhysicalPath = (Join-Path (Split-Path -Parent $root) '%NETARIUM_DISC_LITERAL_DIR%\public') },
        [pscustomobject]@{ Name = 'Unresolved'; ApplicationPool = 'OtherPool'; PhysicalPath = '%UNSET_NETARIUM_VAR%\other' }
    )
}
function Test-NetariumPathOverlap($Left, $Right) {
    $l = [IO.Path]::GetFullPath($Left).TrimEnd('\', '/')
    $r = [IO.Path]::GetFullPath($Right).TrimEnd('\', '/')
    return ($l -ieq $r) -or $l.StartsWith($r + '\', [StringComparison]::OrdinalIgnoreCase) -or $r.StartsWith($l + '\', [StringComparison]::OrdinalIgnoreCase)
}
function Enter-NetariumMaintenanceLock {
    if ($env:NETARIUM_DISC_ALLOW_LOCK -ne '1') { throw 'Preview must not take a lock.' }
    $env:NETARIUM_DISC_LOCKED = '1'
    return [pscustomobject]@{ Stream = (New-Object IO.MemoryStream) }
}
function Start-FullWorker { throw 'Preview or drift failure must not execute PHP.' }
function Read-Host($Prompt) {
    $q = $env:NETARIUM_DISC_ANSWERS
    if ($null -eq $q) { return '' }
    $parts = @($q -split '\|', 2)
    $env:NETARIUM_DISC_ANSWERS = if ($parts.Count -gt 1) { $parts[1] } else { '' }
    return $parts[0]
}
'@
    $common = Join-Path $scratch 'deployment-common.ps1'
    Copy-Item -LiteralPath (Join-Path $repo 'scripts/deployment-common.ps1') -Destination $common
    Add-Content -LiteralPath $common -Value $mockCommon -Encoding ASCII

    $mockContext = @'
function Get-NetariumDeploymentContext {
    param($SiteName, $InstallRoot, $ApplicationPoolName, $PhpCgiPath, $VerificationUrl, $MaintenanceVerificationUrl, [switch]$NonInteractive)
    $running = ($env:NETARIUM_DISC_RUNNING -eq '1')
    $siteId = if ($env:NETARIUM_DISC_DRIFT -eq '1' -and $env:NETARIUM_DISC_LOCKED -eq '1') { '99' } else { '1' }
    $urls = if ($running) { @('http://127.0.0.1/', 'http://[::1]:8081/') } else { @() }
    $bindings = if ($running) { @('http/*:80:', 'http/[::1]:8081:') } else { @() }
    return [pscustomobject]@{
        InstallRoot = $env:NETARIUM_DISC_ROOT; SiteName = 'Inventory'; SiteId = $siteId
        ApplicationPoolName = 'InventoryPool'; PhpCgiPath = (Join-Path (Split-Path -Parent $env:NETARIUM_DISC_PHP) 'php-cgi.exe')
        PhpPath = $env:NETARIUM_DISC_PHP; MaintenanceVerificationUrl = $urls; Running = $running
        SiteState = $(if ($running -or $env:NETARIUM_DISC_RUNNING -eq 'site') { 'Started' } else { 'Stopped' })
        PoolState = $(if ($running -or $env:NETARIUM_DISC_RUNNING -eq 'pool') { 'Started' } else { 'Stopped' })
        Bindings = $bindings
    }
}
function Get-NetariumExplicitDeploymentTarget($SiteName, $InstallRoot, $ApplicationPoolName, $MaintenanceVerificationUrl) {
    Get-NetariumDeploymentContext -SiteName $SiteName -InstallRoot $InstallRoot -ApplicationPoolName $ApplicationPoolName
}
function Assert-NetariumVerificationConnection { param([string[]]$Urls) }
'@
    $contextScript = Join-Path $scratch 'deployment-context.ps1'
    Copy-Item -LiteralPath (Join-Path $repo 'scripts/deployment-context.ps1') -Destination $contextScript
    Add-Content -LiteralPath $contextScript -Value $mockContext -Encoding ASCII

    $env:NETARIUM_DISC_ROOT = $installMock
    $env:NETARIUM_DISC_PHP = $phpCli
    $env:NETARIUM_DISC_RUNNING = '0'
    $env:NETARIUM_DISC_ALLOW_LOCK = '0'
    $env:NETARIUM_DISC_LOCKED = '0'
    $env:NETARIUM_DISC_DRIFT = '0'
    $env:NETARIUM_DISC_WAS = 'Running'
    $env:NETARIUM_DISC_ANSWERS = ''

    $entry = Join-Path $scratch 'backup-full.ps1'
    $restore = Join-Path $scratch 'restore-full.ps1'

    # 1. Stopped site backup preview and workspace overlap guards (public + InstallRoot subdirs)
    $plan = ((& $entry -PlanOnly -NonInteractive 6>&1) -join "`n")
    if (-not $plan.Contains("backup directory: $backupsMock") -or -not $plan.Contains('Backup target: site: Inventory') -or
        -not $plan.Contains('SiteName=detected') -or -not $plan.Contains('BackupDirectory=default') -or
        -not $plan.Contains('will not be started for verification')) {
        throw "Stopped backup preview output mismatch: $plan"
    }
    Assert-Fails { & $entry -PlanOnly -NonInteractive -BackupDirectory (Join-Path $installMock 'public') } 'Workspace overlaps an IIS public root'
    Assert-Fails { & $entry -PlanOnly -NonInteractive -BackupDirectory (Join-Path $installMock 'config') } 'Workspace must be outside InstallRoot'
    Assert-Fails { & $entry -PlanOnly -NonInteractive -BackupDirectory (Join-Path $installMock 'data') } 'Workspace must be outside InstallRoot'
    Assert-Fails { & $entry -PlanOnly -NonInteractive -BackupDirectory $otherPublic } 'Workspace overlaps an IIS public root'
    Assert-Fails { & $entry -PlanOnly -NonInteractive -BackupDirectory ([IO.Path]::GetPathRoot($scratch)) } 'Workspace cannot be a filesystem root.'
    $sharedWorkspace = Join-Path $scratch 'shared'
    New-Item -ItemType Directory -Path $sharedWorkspace | Out-Null
    $beforeAcl = (Get-Acl -LiteralPath $sharedWorkspace).Sddl
    Assert-Fails { & $entry -PlanOnly -NonInteractive -BackupDirectory $sharedWorkspace } 'Existing workspace is not private.*'
    if ((Get-Acl -LiteralPath $sharedWorkspace).Sddl -cne $beforeAcl) { throw 'Inspecting a shared workspace mutated its ACL.' }
    $legacyWorkspace = Join-Path $installMock 'private-backups'
    $target = @{ InstallRoot = $installMock; SiteName = 'Inventory'; ApplicationPoolName = 'InventoryPool' }
    $target['PhpPath'] = $phpCli
    $legacyPlan = ((& $entry @target -PlanOnly -NonInteractive -BackupDirectory $legacyWorkspace 6>&1) -join "`n")
    if (-not $legacyPlan.Contains("backup directory: $legacyWorkspace")) { throw 'Explicit backup workspace was not retained.' }
    & {
        . (Join-Path $scratch 'full-backup-common.ps1')
        function Assert-NetariumAppPoolIdentityIsolation($ApplicationPoolName) {}
        $raceWorkspace = $null
        function Invoke-FullWorker($Worker, $Request) {
            if ($raceWorkspace) { New-Item -ItemType Directory -Path $raceWorkspace | Out-Null }
            $storage = Join-Path $installMock 'data'
            @{
                storage_dir = $storage; db_file = (Join-Path $storage 'db.sqlite')
                floor_plan_directory = (Join-Path $storage 'floorplans')
                device_image_directory = (Join-Path $storage 'device_images')
                operation_lock_file = (Join-Path $storage 'operation.lock')
            }
        }
        function Get-IisState($SiteName, $ApplicationPoolName) {
            @{
                SiteExists = $true; AppPoolExists = $true
                Site = @{ ApplicationPool = $ApplicationPoolName; PhysicalPath = (Join-Path $installMock 'public'); State = 'Stopped' }
                AppPool = @{ State = 'Stopped' }
            }
        }
        function Set-NetariumPrivateAcl($Path) {
            if ($Path -ne $legacyWorkspace) { throw "Unexpected ACL change: $Path" }
        }
        $context = Get-FullContext -InstallRoot $installMock -SiteName Inventory -ApplicationPoolName InventoryPool -WorkRoot $legacyWorkspace
        if ($context.WorkRoot -ne $legacyWorkspace) { throw 'Explicit workspace did not pass runtime preflight.' }
        Assert-Fails { Get-FullContext -InstallRoot $installMock -SiteName Inventory -ApplicationPoolName InventoryPool -WorkRoot $legacyWorkspace -RequireOutsideInstallRoot } 'Workspace must be outside InstallRoot'
        Assert-Fails { Get-FullContext -InstallRoot $installMock -SiteName Inventory -ApplicationPoolName InventoryPool -WorkRoot $otherPublic } 'Workspace overlaps an IIS public root'
        Assert-Fails { Get-FullContext -InstallRoot $installMock -SiteName Inventory -ApplicationPoolName InventoryPool -WorkRoot (Join-Path $installMock 'data') } 'Workspace overlaps live data'
        Remove-Item -LiteralPath $legacyWorkspace
        $raceWorkspace = Join-Path $scratch 'appeared-during-inspection'
        Assert-Fails { Get-FullContext -InstallRoot $installMock -SiteName Inventory -ApplicationPoolName InventoryPool -WorkRoot $raceWorkspace } 'Existing workspace is not private.*'
    }

    # 2. Running site preview reports maintenance verification URLs
    $env:NETARIUM_DISC_RUNNING = '1'
    $runningPlan = ((& $entry -PlanOnly -NonInteractive 6>&1) -join "`n")
    if (-not $runningPlan.Contains('Maintenance verification: http://127.0.0.1/, http://[::1]:8081/') -or
        -not $runningPlan.Contains('Will stop IIS: site, application pool.')) {
        throw "Running backup preview did not report verification URLs: $runningPlan"
    }
    $env:NETARIUM_DISC_RUNNING = 'site'
    if (-not $runningPlan.Contains('VerificationUrl=detected')) { throw 'Running preview did not report URL source.' }
    $mixedPlan = ((& $entry -PlanOnly -NonInteractive 6>&1) -join "`n")
    if (-not $mixedPlan.Contains('Will stop IIS: site.') -or -not $mixedPlan.Contains('HTTP verification is skipped')) {
        throw "Mixed-state backup preview output mismatch: $mixedPlan"
    }
    $env:NETARIUM_DISC_RUNNING = '0'

    # 3. Declining confirmation cancels before taking a lock or executing PHP
    $env:NETARIUM_DISC_ANSWERS = 'n'
    $cancelled = ((& $entry 6>&1) -join "`n")
    if (-not $cancelled.Contains('Backup cancelled.')) { throw "Backup cancel output mismatch: $cancelled" }

    # 4. Explicit -PhpPath mismatch and stopped WAS service are rejected
    Assert-Fails { & $entry -PlanOnly -NonInteractive -PhpPath $otherPhpCli } '*-PhpPath does not match*'
    $env:NETARIUM_DISC_WAS = 'Stopped'
    Assert-Fails { & $entry -PlanOnly -NonInteractive } "*Start IIS service 'WAS'*"
    $env:NETARIUM_DISC_WAS = 'Running'

    # 5. Post-lock IIS drift aborts before worker execution
    $env:NETARIUM_DISC_ALLOW_LOCK = '1'
    $env:NETARIUM_DISC_DRIFT = '1'
    $env:NETARIUM_DISC_LOCKED = '0'
    Assert-Fails { & $entry -NonInteractive } '*changed after discovery; rerun the operation.*'
    $env:NETARIUM_DISC_ALLOW_LOCK = '0'
    $env:NETARIUM_DISC_DRIFT = '0'
    $env:NETARIUM_DISC_LOCKED = '0'

    # 6. Restore preview, workspace overlap, archive selection (numbered / quoted path / whitespace cancel) and non-interactive guard
    $archive = Join-Path $scratch 'chosen.zip'
    [IO.File]::WriteAllText($archive, '')
    $plan = (& $restore -PlanOnly -NonInteractive -Archive $archive 6>&1) -join "`n"
    if (-not $plan.Contains("work directory: $installMock-work") -or -not $plan.Contains("archive: $archive") -or
        -not $plan.Contains('will not be started for verification')) {
        throw "Restore preview did not report archive, work directory and stopped notice: $plan"
    }
    $legacyPlan = ((& $restore @target -PlanOnly -NonInteractive -Archive $archive -WorkRoot $legacyWorkspace 6>&1) -join "`n")
    if (-not $legacyPlan.Contains("work directory: $legacyWorkspace")) { throw 'Explicit restore workspace was not retained.' }
    if (-not $legacyPlan.Contains('Archive=explicit')) { throw 'Explicit restore archive source was not shown.' }
    Assert-Fails { & $restore -PlanOnly -NonInteractive -Archive $archive -WorkRoot $otherPublic } 'Workspace overlaps an IIS public root'
    $env:NETARIUM_DISC_RUNNING = 'pool'
    $mixedPlan = ((& $restore -PlanOnly -NonInteractive -Archive $archive 6>&1) -join "`n")
    if (-not $mixedPlan.Contains('Will stop IIS: application pool.') -or -not $mixedPlan.Contains('HTTP verification is skipped')) {
        throw "Mixed-state restore preview output mismatch: $mixedPlan"
    }
    $env:NETARIUM_DISC_RUNNING = '0'
    Assert-Fails { & $restore -PlanOnly -NonInteractive -Archive $archive -WorkRoot (Join-Path $installMock 'config') } 'Workspace must be outside InstallRoot'
    Assert-Fails { & $restore -NonInteractive } 'Non-interactive restore requires -Archive.'
    foreach ($parameter in @('InstallRoot', 'SiteName', 'ApplicationPoolName')) {
        $empty = @{}; $empty[$parameter] = ''
        Assert-Fails { & $entry @empty -PlanOnly -NonInteractive } "*$parameter*"
        Assert-Fails { & $restore @empty -NonInteractive -Archive $archive } "*$parameter*"
    }

    # Numbered selection picks newest archive (zip2)
    New-Item -ItemType Directory -Path $backupsMock | Out-Null
    [IO.File]::WriteAllText($zip1, '')
    [IO.File]::WriteAllText($zip2, '')
    (Get-Item -LiteralPath $zip1).LastWriteTimeUtc = [DateTime]::UtcNow.AddMinutes(-10)
    (Get-Item -LiteralPath $zip2).LastWriteTimeUtc = [DateTime]::UtcNow
    $env:NETARIUM_DISC_ANSWERS = '1'
    $numPlan = ((& $restore -PlanOnly 6>&1) -join "`n")
    if (-not $numPlan.Contains("archive: $zip2")) { throw "Numbered restore selection did not pick newest archive: $numPlan" }

    # Quoted path input is trimmed and accepted
    $env:NETARIUM_DISC_ANSWERS = ('"' + $archive + '"')
    $quotedPlan = ((& $restore -PlanOnly 6>&1) -join "`n")
    if (-not $quotedPlan.Contains("archive: $archive")) { throw "Quoted restore path was not accepted: $quotedPlan" }

    # Whitespace-only input cancels cleanly
    $env:NETARIUM_DISC_ANSWERS = '   '
    $wsCancel = ((& $restore -PlanOnly 6>&1) -join "`n")
    if (-not $wsCancel.Contains('Restore cancelled.')) { throw "Whitespace input did not cancel restore selection: $wsCancel" }

    # Declining restore confirmation cancels before taking a lock
    $env:NETARIUM_DISC_ANSWERS = 'n'
    $restoreCancel = ((& $restore -Archive $archive 6>&1) -join "`n")
    if (-not $restoreCancel.Contains('Restore cancelled.')) { throw "Declining restore confirmation did not cancel: $restoreCancel" }

    # Post-lock IIS drift aborts restore before PHP worker starts
    $env:NETARIUM_DISC_ALLOW_LOCK = '1'
    $env:NETARIUM_DISC_DRIFT = '1'
    $env:NETARIUM_DISC_LOCKED = '0'
    $env:NETARIUM_DISC_ANSWERS = 'n'
    Assert-Fails { & $restore @target -Archive $archive -WorkRoot $legacyWorkspace } '*changed after discovery; rerun the operation.*'
    if ($env:NETARIUM_DISC_LOCKED -ne '1' -or $env:NETARIUM_DISC_ANSWERS -ne 'n') {
        throw 'Legacy explicit restore did not reach the locked target recheck without asking for confirmation.'
    }
    $env:NETARIUM_DISC_LOCKED = '0'
    Assert-Fails { & $restore -NonInteractive -Archive $archive } '*changed after discovery; rerun the operation.*'

    Write-Host 'PASS: backup and restore previews, workspace overlap, archive selection, drift check and non-interactive archive requirement.'
} finally {
    foreach ($var in @('NETARIUM_DISC_ROOT','NETARIUM_DISC_PHP','NETARIUM_DISC_RUNNING','NETARIUM_DISC_ALLOW_LOCK','NETARIUM_DISC_LOCKED','NETARIUM_DISC_DRIFT','NETARIUM_DISC_WAS','NETARIUM_DISC_ANSWERS')) {
        Remove-Item ("Env:$var") -ErrorAction SilentlyContinue
    }
    Remove-Item -LiteralPath $scratch -Recurse -Force
}
