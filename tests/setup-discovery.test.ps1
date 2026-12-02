$ErrorActionPreference = 'Stop'
$repo = Split-Path -Parent $PSScriptRoot
$scratch = Join-Path ([IO.Path]::GetTempPath()) ('netarium-setup-plan-' + [Guid]::NewGuid())
$release = Join-Path $scratch 'release'
$scripts = Join-Path $release 'scripts'
try {
    New-Item -ItemType Directory -Path $scripts -Force | Out-Null
    foreach ($file in @('setup-iis.ps1', 'deployment-common.ps1', 'deployment-context.ps1')) {
        Copy-Item -LiteralPath (Join-Path $repo "scripts/$file") -Destination $scripts
    }
    $root = Join-Path $scratch 'app'
    $cgi = Join-Path $scratch 'php-cgi.exe'
    [IO.File]::WriteAllText($cgi, '')
    [IO.File]::WriteAllText((Join-Path $scratch 'php.exe'), '')
    @'
$script:NetariumIisDefaults.InstallRoot = Join-Path $fixtureRoot 'app'
function Assert-Administrator {}
function Assert-WebAdministration {}
function Get-Service($Name, $ErrorAction) { @{ Status = 'Running' } }
function Get-Website($ErrorAction) {
    if ($mode -ne 'new') {
        $physical = switch ($mode) {
            'existing' { Join-Path $fixtureRoot 'app/public' }
            'rollback' { Join-Path $fixtureRoot 'app-rollback/public' }
            default { Join-Path $fixtureRoot 'other/public' }
        }
        if ($pathConflict.Kind -eq 'site' -and (-not $pathConflict.AfterLock -or $lockFixture.Stream)) {
            $physical = Join-Path $fixtureRoot 'app/public'
        }
        $port = if ($mode -in @('existing', 'rollback')) { 8082 } else { 80 }
        $hostHeader = switch ($mode) {
            'localhost' { 'localhost' }
            'loopback' { '127.0.0.1' }
            default { '' }
        }
        [pscustomobject]@{ Name = 'Inventory'; Id = $(if ($lockFixture.Stream -and $lockFixture.Drift) { 2 } else { 1 })
            PhysicalPath = $physical; ApplicationPool = 'InventoryPool'
            Bindings = @{ Collection = @([pscustomobject]@{ protocol = 'http'; bindingInformation = "127.0.0.1:${port}:$hostHeader" }) } }
    }
}
function Get-WebBinding($Name, $ErrorAction) { (Get-Website).Bindings.Collection }
function Get-WebConfiguration($PSPath, $Location, $Filter, $ErrorAction) {}
function Get-WebApplication($Site, $ErrorAction) {
    if ($pathConflict.Kind -eq 'application' -and (-not $pathConflict.AfterLock -or $lockFixture.Stream)) {
        [pscustomobject]@{ Path = '/child'; PhysicalPath = (Join-Path $fixtureRoot 'app/data') }
    } elseif ($pathConflict.Kind -eq 'application-directory') {
        [pscustomobject]@{ Path = '/child'; PhysicalPath = (Join-Path $fixtureRoot 'other/child') }
    }
}
function Get-WebVirtualDirectory($Site, $Application, $ErrorAction) {
    $kind = if ($Application -eq 'child') { 'application-directory' } else { 'directory' }
    if ($pathConflict.Kind -eq $kind -and (-not $pathConflict.AfterLock -or $lockFixture.Stream)) {
        [pscustomobject]@{ PhysicalPath = (Join-Path $fixtureRoot 'app/data') }
    }
}
function Assert-NetariumMaintenanceRecoveryTarget($InstallRoot, $Maintenance) {}
function Assert-NetariumAppPoolIdentityIsolation($ApplicationPoolName) {
    if ($lockFixture.UnsupportedIdentity) { throw 'The existing pool uses a built-in shared identity.' }
}
function Get-NetariumWebCollection($PSPath, $Filter) {
    if ($Filter -like '*handlers*') { @{ path = '*.php'; modules = 'FastCgiModule'; scriptProcessor = $fakeCgi } }
    else { [pscustomobject]@{ fullPath = $fakeCgi; arguments = ''; activityTimeout = 111; requestTimeout = 222 } }
}
function Get-IisState($SiteName, $ApplicationPoolName, $PhpCgiPath) {
    $found = $mode -eq 'existing'
    [pscustomobject]@{ SiteExists = $found; AppPoolExists = $found; SiteLocationExists = $false; FastCgi = @()
        Site = @{ ApplicationPool = 'InventoryPool'; PhysicalPath = (Join-Path $fixtureRoot 'app/public'); EnvironmentVariables = @(); State = 'Started' }
        AppPool = @{ EnvironmentVariables = @(); State = 'Started' } }
}
function Assert-ReleaseLayout($SourcePath) { @{ Root = $SourcePath } }
function Enter-NetariumMaintenanceLock($InstallRoot) {
    if ($lockFixture.Busy) { throw 'Another maintenance CLI owns this installation.' }
    if (-not ($lockFixture.Drift -or $lockFixture.UnsupportedIdentity -or $pathConflict.AfterLock)) { throw 'Preview or cancel must not acquire the maintenance lock.' }
    $lockFixture.Stream = [IO.MemoryStream]::new()
    @{ Stream = $lockFixture.Stream }
}
function New-NetariumSnapshot { throw 'Preview must not write or create a snapshot.' }
function Read-Host($Prompt) { $answers.Dequeue() }
'@ | Add-Content -LiteralPath (Join-Path $scripts 'deployment-common.ps1') -Encoding ASCII
    $entry = Join-Path $scripts 'setup-iis.ps1'
    $fixtureRoot = $scratch
    $fakeCgi = $cgi
    $answers = [Collections.Generic.Queue[string]]::new()
    $lockFixture = @{ Stream = $null; Drift = $false; Busy = $false; UnsupportedIdentity = $false }
    $pathConflict = @{ Kind = ''; AfterLock = $false }
    $mode = 'new'
    foreach ($answer in @('4', $cgi, 'y')) { $answers.Enqueue($answer) }
    $preview = (& $entry -PlanOnly 6>&1) -join "`n"
    if (-not $preview.Contains('Verification URL: http://127.0.0.1/') -or -not $preview.Contains('PHP memory: 512 MiB') -or
        -not $preview.Contains('InstallRoot=default') -or -not $preview.Contains('PhpCgiPath=selected') -or
        (Test-Path -LiteralPath $root)) { throw "Unexpected recommended plan: $preview" }
    $mode = 'conflict'
    foreach ($answer in @('4', $cgi, 'y')) { $answers.Enqueue($answer) }
    $caught = $null
    try { & $entry -PlanOnly 6>$null } catch { $caught = $_.Exception.Message }
    if ($caught -notlike '*requested binding overlaps*') { throw "Expected binding conflict, got: $caught" }
    foreach ($answer in @('4', $cgi, '7', 'localhost', 'y')) { $answers.Enqueue($answer) }
    $namedPlan = (& $entry -PlanOnly 6>&1) -join "`n"
    if (-not $namedPlan.Contains('Setup previewed.')) { throw "A named binding should coexist with the default binding: $namedPlan" }
    $mode = 'localhost'
    foreach ($answer in @('4', $cgi, 'y')) { $answers.Enqueue($answer) }
    $preview = (& $entry -PlanOnly 6>&1) -join "`n"
    if (-not $preview.Contains('Verification URL: http://127.0.0.1/') -or (Test-Path -LiteralPath $root)) { throw "Existing localhost must not receive the default probe: $preview" }
    $mode = 'loopback'
    foreach ($answer in @('4', $cgi, 'y')) { $answers.Enqueue($answer) }
    $caught = $null
    try { & $entry -PlanOnly 6>$null } catch { $caught = $_.Exception.Message }
    if ($caught -notlike '*default verification URL overlaps*') { throw "Expected verification host conflict, got: $caught" }
    $mode = 'rollback'
    foreach ($answer in @('4', $cgi, 'y')) { $answers.Enqueue($answer) }
    $caught = $null
    try { & $entry -PlanOnly 6>$null } catch { $caught = $_.Exception.Message }
    if ($caught -notlike '*overlaps the rollback directory*') { throw "Expected rollback directory conflict, got: $caught" }
    $mode = 'existing'
    foreach ($answer in @('e', '1')) { $answers.Enqueue($answer) }
    $preview = (& $entry -PlanOnly 6>&1) -join "`n"
    if (-not $preview.Contains('site: Inventory; pool: InventoryPool') -or -not $preview.Contains('http://127.0.0.1:8082/') -or
        -not $preview.Contains('FastCGI activity/request: 111/222 s') -or (Test-Path -LiteralPath $root)) {
        throw "Unexpected existing site plan: $preview"
    }
    if (-not $preview.Contains('ApplicationPoolName=detected') -or -not $preview.Contains('VerificationUrl=detected')) {
        throw "Existing site sources missing: $preview"
    }
    New-Item -ItemType Directory -Path (Join-Path $root 'config') -Force | Out-Null
    $configPath = Join-Path $root 'config/app.php'
    [IO.File]::WriteAllText($configPath, '<?php return [];')
    foreach ($answer in @('e', '1')) { $answers.Enqueue($answer) }
    $repeatPlan = (& $entry -PlanOnly 6>&1) -join "`n"
    if (-not $repeatPlan.Contains('Will stop IIS: site, application pool.') -or
        $repeatPlan.Contains('No running IIS site or application pool will be stopped.')) {
        throw "Reapplying setup must warn about stopping the live site and pool: $repeatPlan"
    }
    Remove-Item -LiteralPath $root -Recurse -Force
    foreach ($answer in @('e', '1', 'n')) { $answers.Enqueue($answer) }
    $cancelled = (& $entry 6>&1) -join "`n"
    if (-not $cancelled.Contains('Setup cancelled.') -or (Test-Path -LiteralPath $root)) { throw 'Declining existing setup modified the target.' }
    foreach ($busy in @($true, $false)) {
        $lockFixture.Busy = $busy
        $lockFixture.Drift = -not $busy
        foreach ($answer in @('e', '1', 'y')) { $answers.Enqueue($answer) }
        $caught = $null
        try { & $entry 6>$null } catch { $caught = $_.Exception.Message }
        $expected = if ($busy) { '*Another maintenance CLI owns*' } else { '*changed after confirmation*' }
        if ($caught -notlike $expected -or (Test-Path -LiteralPath $root)) { throw "Setup did not stop before applying changes: $caught" }
    }
    $lockFixture.Drift = $false
    $lockFixture.UnsupportedIdentity = $true
    foreach ($answer in @('e', '1', 'y')) { $answers.Enqueue($answer) }
    $caught = $null
    try { & $entry 6>$null } catch { $caught = $_.Exception.Message }
    if ($caught -notlike '*built-in shared identity*' -or (Test-Path -LiteralPath $root)) {
        throw "An unsupported pool identity did not stop setup before applying changes: $caught"
    }
    if ($lockFixture.Stream.CanWrite) { throw 'The setup lock leaked after a rejected configuration change.' }
    $lockFixture.UnsupportedIdentity = $false
    $mode = 'conflict'
    $explicit = @{
        InstallRoot = $root; SiteName = 'Netarium'; ApplicationPoolName = 'NetariumPool'; PhpCgiPath = $cgi
        Protocol = 'http'; HostName = 'netarium.example.test'; Port = 8083; NonInteractive = $true
        MinimumPhpMemoryLimitMiB = 512; MinimumPhpMaxExecutionTimeSeconds = 300
        FastCgiActivityTimeoutSeconds = 300; FastCgiRequestTimeoutSeconds = 300
    }
    foreach ($kind in @('site', 'application', 'directory', 'application-directory')) {
        foreach ($afterLock in @($false, $true)) {
            $lockFixture.Stream = $null
            $pathConflict.Kind = $kind
            $pathConflict.AfterLock = $afterLock
            $caught = $null
            try { & $entry @explicit -PlanOnly:(-not $afterLock) 6>$null } catch { $caught = $_.Exception.Message }
            if ($caught -notlike "*IIS site 'Inventory' overlaps the target installation path*" -or (Test-Path -LiteralPath $root) -or
                $afterLock -ne ($null -ne $lockFixture.Stream) -or ($afterLock -and $lockFixture.Stream.CanWrite)) {
                throw "Explicit setup did not reject $kind overlap safely (after lock: $afterLock): $caught"
            }
        }
    }
    Write-Host 'PASS: guided setup, explicit IIS path overlaps before and after locking, cancellation, binding and lock conflicts.'
} finally {
    if (Test-Path -LiteralPath $scratch) { Remove-Item -LiteralPath $scratch -Recurse -Force }
}
