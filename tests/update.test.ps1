<#
.SYNOPSIS
    update.ps1 preflight IIS service check and failure diagnostics tests

.DESCRIPTION
    Tests WAS/W3SVC service preflight checks and error detail formatting both
    at the function level and by executing a copy of scripts/update.ps1 in an
    isolated mock sandbox under Windows PowerShell 5.1 / StrictMode 2.0.
#>

[CmdletBinding()]
param()

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2.0

$repoRoot = Split-Path -Parent $PSScriptRoot
$updateScript = Join-Path $repoRoot 'scripts/update.ps1'

if (-not (Test-Path -LiteralPath $updateScript -PathType Leaf)) {
    throw "update.ps1 not found at $updateScript"
}

$ast = [System.Management.Automation.Language.Parser]::ParseFile($updateScript, [ref]$null, [ref]$null)
$functionAsts = $ast.FindAll({ $args[0] -is [System.Management.Automation.Language.FunctionDefinitionAst] }, $true)
foreach ($fn in $functionAsts) {
    if ($fn.Name -in @('Assert-NetariumIisServicesRunning', 'Get-NetariumErrorMessage', 'Format-NetariumFailureDetails')) {
        Invoke-Expression $fn.Extent.Text
    }
}

$testsRun = 0
$testsPassed = 0

function Assert-Test {
    param(
        [string]$Name,
        [scriptblock]$Condition,
        [string]$ErrorMessage = ''
    )

    $script:testsRun++
    try {
        $result = & $Condition
        if ($result) {
            Write-Host "  [PASS] $Name" -ForegroundColor Green
            $script:testsPassed++
        } else {
            Write-Host "  [FAIL] ${Name}: $ErrorMessage" -ForegroundColor Red
            throw "Assertion failed: $Name"
        }
    } catch {
        Write-Host "  [FAIL] ${Name}: $($_.Exception.Message)" -ForegroundColor Red
        throw
    }
}

Write-Host '=== Testing update.ps1 IIS service preflight and error diagnostics ===' -ForegroundColor Cyan

$script:mockServiceStatuses = @{
    WAS = 'Running'
    W3SVC = 'Running'
}
$script:startServiceCalls = @()

function Get-Service {
    param(
        [string]$Name,
        [string]$ErrorAction
    )
    if ($script:mockServiceStatuses.ContainsKey($Name) -and $null -ne $script:mockServiceStatuses[$Name]) {
        return [pscustomobject]@{
            Name = $Name
            Status = $script:mockServiceStatuses[$Name]
        }
    }
    return $null
}

function Start-Service {
    param([string]$Name)
    $script:startServiceCalls += $Name
    throw 'Start-Service must not be called by update.ps1.'
}

Assert-Test -Name 'Assert-NetariumIisServicesRunning succeeds when WAS and W3SVC are Running' -Condition {
    $script:mockServiceStatuses = @{ WAS = 'Running'; W3SVC = 'Running' }
    $script:startServiceCalls = @()
    Assert-NetariumIisServicesRunning
    $script:startServiceCalls.Count -eq 0
}

Assert-Test -Name 'Assert-NetariumIisServicesRunning rejects stopped WAS without starting services' -Condition {
    $script:mockServiceStatuses = @{ WAS = 'Stopped'; W3SVC = 'Running' }
    $script:startServiceCalls = @()
    try {
        Assert-NetariumIisServicesRunning
        return $false
    } catch {
        $msg = $_.Exception.Message
        return ($msg -like '*WAS*' -and
            $msg -like '*Windows Process Activation Service*' -and
            $msg -like '*Stopped*' -and
            $msg -like '*re-run update.ps1*' -and
            $msg -notlike '*W3SVC*' -and
            $script:startServiceCalls.Count -eq 0)
    }
}

Assert-Test -Name 'Assert-NetariumIisServicesRunning rejects stopped W3SVC without starting services' -Condition {
    $script:mockServiceStatuses = @{ WAS = 'Running'; W3SVC = 'Stopped' }
    $script:startServiceCalls = @()
    try {
        Assert-NetariumIisServicesRunning
        return $false
    } catch {
        $msg = $_.Exception.Message
        return ($msg -like '*W3SVC*' -and
            $msg -like '*World Wide Web Publishing Service*' -and
            $msg -like '*Stopped*' -and
            $msg -like '*re-run update.ps1*' -and
            $msg -notlike '*WAS*' -and
            $script:startServiceCalls.Count -eq 0)
    }
}

Assert-Test -Name 'Assert-NetariumIisServicesRunning reports both services when both are stopped' -Condition {
    $script:mockServiceStatuses = @{ WAS = 'Stopped'; W3SVC = 'Paused' }
    try {
        Assert-NetariumIisServicesRunning
        return $false
    } catch {
        $msg = $_.Exception.Message
        return ($msg -like '*WAS*Stopped*' -and $msg -like '*W3SVC*Paused*')
    }
}

Assert-Test -Name 'Assert-NetariumIisServicesRunning reports missing services as NotFound' -Condition {
    $script:mockServiceStatuses = @{ WAS = $null; W3SVC = 'Running' }
    try {
        Assert-NetariumIisServicesRunning
        return $false
    } catch {
        $msg = $_.Exception.Message
        return ($msg -like '*WAS*NotFound*' -and $msg -like '*re-run update.ps1*')
    }
}

Assert-Test -Name 'Format-NetariumFailureDetails includes file, line, stack trace and omits line text' -Condition {
    $secretMarker = 'CONFIG_VAL_XYZ_98765'
    function Invoke-FailureTarget {
        param([string]$Opaque)
        throw 'Synthetic failure inside helper.'
    }
    try {
        Invoke-FailureTarget -Opaque 'CONFIG_VAL_XYZ_98765'
        return $false
    } catch {
        $err = $_
        $msg = Get-NetariumErrorMessage -ErrorRecord $err
        $details = Format-NetariumFailureDetails -ErrorRecord $err
        return ($msg -eq 'Synthetic failure inside helper.' -and
            $details -match 'Error location: .*update\.test\.ps1:[0-9]+' -and
            $details -like '*Script stack trace:*' -and
            $details -like '*Invoke-FailureTarget*' -and
            $details -notlike "*$secretMarker*")
    }
}

Assert-Test -Name 'Get-NetariumErrorMessage and Format-NetariumFailureDetails handle partial objects under StrictMode 2.0' -Condition {
    $plainMessage = Get-NetariumErrorMessage -ErrorRecord 'plain failure'
    $nullMessage = Get-NetariumErrorMessage -ErrorRecord $null
    $partialDetails = Format-NetariumFailureDetails -ErrorRecord ([pscustomobject]@{}) -Label 'Original'
    return ($plainMessage -eq 'plain failure' -and
        $nullMessage -eq '' -and
        $partialDetails -like '*Original Error location: <unknown>:<unknown>*' -and
        $partialDetails -like '*Original Script stack trace:*<unavailable>*')
}

# End-to-end sandbox execution of scripts/update.ps1 with mocked boundaries
$sandbox = Join-Path ([IO.Path]::GetTempPath()) ('netarium-update-test-' + [guid]::NewGuid().ToString('N'))
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
$ascii = [System.Text.Encoding]::ASCII

function Invoke-SandboxUpdate {
    param(
        [string]$SandboxDir,
        [string]$Mode,
        [string]$WasStatus = 'Running',
        [string]$W3svcStatus = 'Running',
        [switch]$PlanOnly,
        [switch]$Discover,
        [switch]$Interactive,
        [string]$StdinText = $null,
        [string]$SiteState = 'Stopped',
        [string]$PoolState = 'Stopped',
        [string]$Bindings = ''
    )

    $sourceDir = Join-Path $SandboxDir 'source'
    $scriptsDir = Join-Path $sourceDir 'scripts'
    $installDir = Join-Path $SandboxDir 'install'
    $rollbackDir = Join-Path $SandboxDir 'rollback'
    $eventsFile = Join-Path $SandboxDir 'events.log'
    $phpCmd = Join-Path $SandboxDir 'php\php-cgi.exe'

    $stdoutFile = Join-Path $SandboxDir 'stdout.log'
    $stderrFile = Join-Path $SandboxDir 'stderr.log'
    $stdinFile = Join-Path $SandboxDir 'stdin.txt'
    if (Test-Path -LiteralPath $eventsFile) { Remove-Item -LiteralPath $eventsFile -Force }
    if (Test-Path -LiteralPath $stdoutFile) { Remove-Item -LiteralPath $stdoutFile -Force }
    if (Test-Path -LiteralPath $stderrFile) { Remove-Item -LiteralPath $stderrFile -Force }
    if (Test-Path -LiteralPath $stdinFile) { Remove-Item -LiteralPath $stdinFile -Force }

    $env:NETARIUM_TEST_MODE = $Mode
    $env:NETARIUM_TEST_WAS = $WasStatus
    $env:NETARIUM_TEST_W3SVC = $W3svcStatus
    $env:NETARIUM_TEST_EVENTS = $eventsFile
    $env:NETARIUM_TEST_SITE_STATE = $SiteState
    $env:NETARIUM_TEST_POOL_STATE = $PoolState
    $env:NETARIUM_TEST_BINDINGS = $Bindings
    $env:NETARIUM_TEST_DISCOVER = [int]($Discover -or $PlanOnly)

    try {
        $argList = @('-NoProfile')
        if (-not $Interactive) { $argList += '-NonInteractive' }
        $argList += @(
            '-ExecutionPolicy', 'Bypass',
            '-File', ('"' + (Join-Path $scriptsDir 'update.ps1') + '"')
        )
        if ($PlanOnly) {
            $argList += @('-PlanOnly', '-NonInteractive')
        } elseif ($Discover) {
            if (-not $Interactive) { $argList += '-NonInteractive' }
        } else {
            $argList += @(
                '-SourcePath', ('"' + $sourceDir + '"'),
                '-InstallRoot', ('"' + $installDir + '"'),
                '-SiteName', 'NetariumTest',
                '-ApplicationPoolName', 'NetariumTestPool',
                '-PhpCgiPath', ('"' + $phpCmd + '"'),
                '-RollbackRoot', ('"' + $rollbackDir + '"'),
                '-VerificationUrl', 'http://localhost/'
            )
        }
        $startParams = @{
            FilePath = 'powershell.exe'
            ArgumentList = $argList
            NoNewWindow = $true
            Wait = $true
            PassThru = $true
            RedirectStandardOutput = $stdoutFile
            RedirectStandardError = $stderrFile
        }
        if ($null -ne $StdinText) {
            [IO.File]::WriteAllText($stdinFile, $StdinText, [System.Text.Encoding]::ASCII)
            $startParams.RedirectStandardInput = $stdinFile
        }
        $proc = Start-Process @startParams
        $exitCode = $proc.ExitCode
        $stdout = if (Test-Path -LiteralPath $stdoutFile -PathType Leaf) { [IO.File]::ReadAllText($stdoutFile) } else { '' }
        $stderr = if (Test-Path -LiteralPath $stderrFile -PathType Leaf) { [IO.File]::ReadAllText($stderrFile) } else { '' }
        $combined = @($stdout, $stderr) -join [Environment]::NewLine
    } finally {
        Remove-Item Env:NETARIUM_TEST_MODE -ErrorAction SilentlyContinue
        Remove-Item Env:NETARIUM_TEST_WAS -ErrorAction SilentlyContinue
        Remove-Item Env:NETARIUM_TEST_W3SVC -ErrorAction SilentlyContinue
        Remove-Item Env:NETARIUM_TEST_EVENTS -ErrorAction SilentlyContinue
        Remove-Item Env:NETARIUM_TEST_SITE_STATE -ErrorAction SilentlyContinue
        Remove-Item Env:NETARIUM_TEST_POOL_STATE -ErrorAction SilentlyContinue
        Remove-Item Env:NETARIUM_TEST_BINDINGS -ErrorAction SilentlyContinue
        Remove-Item Env:NETARIUM_TEST_DISCOVER -ErrorAction SilentlyContinue
    }

    $events = if (Test-Path -LiteralPath $eventsFile -PathType Leaf) {
        @(Get-Content -LiteralPath $eventsFile -Encoding UTF8)
    } else {
        @()
    }

    return [pscustomobject]@{
        ExitCode = $exitCode
        Output = $combined
        CompactOutput = ($combined -replace '\r?\n', '')
        Events = $events
    }
}

try {
    $sourceDir = Join-Path $sandbox 'source'
    $scriptsDir = Join-Path $sourceDir 'scripts'
    $installDir = Join-Path $sandbox 'install'
    $rollbackDir = Join-Path $sandbox 'rollback'
    $phpDir = Join-Path $sandbox 'php'

    foreach ($dir in @(
        $sourceDir,
        (Join-Path $sourceDir 'public'),
        (Join-Path $sourceDir 'src'),
        (Join-Path $sourceDir 'templates'),
        (Join-Path $sourceDir 'resources'),
        (Join-Path $sourceDir 'scripts'),
        (Join-Path $sourceDir 'config'),
        $installDir,
        (Join-Path $installDir 'public'),
        (Join-Path $installDir 'config'),
        (Join-Path $installDir 'data'),
        $rollbackDir,
        $phpDir
    )) {
        New-Item -ItemType Directory -Path $dir -Force | Out-Null
    }

    Copy-Item -LiteralPath $updateScript -Destination (Join-Path $scriptsDir 'update.ps1') -Force
    Copy-Item -LiteralPath (Join-Path $repoRoot 'scripts/deployment-context.ps1') -Destination $scriptsDir
    Copy-Item -LiteralPath (Join-Path $repoRoot 'scripts/deployment-common.ps1') -Destination $scriptsDir
    [IO.File]::WriteAllText((Join-Path $sourceDir 'bootstrap.php'), '<?php', $utf8NoBom)
    [IO.File]::WriteAllText((Join-Path $sourceDir 'version.php'), '<?php return "2.0.2";', $utf8NoBom)
    [IO.File]::WriteAllText((Join-Path $sourceDir 'config/app.example.php'), '<?php return [];', $utf8NoBom)
    [IO.File]::WriteAllText((Join-Path $sourceDir 'public/index.php'), '<?php echo "new";', $utf8NoBom)
    [IO.File]::WriteAllText((Join-Path $sourceDir 'scripts/check-password-runtime.php'), '<?php', $utf8NoBom)
    [IO.File]::WriteAllText((Join-Path $sourceDir 'scripts/check-install.php'), '<?php echo json_encode(["ok" => true]);', $utf8NoBom)
    New-Item -ItemType Directory -Path (Join-Path $installDir 'scripts') -Force | Out-Null
    [IO.File]::WriteAllText((Join-Path $installDir 'scripts/check-install.php'), '<?php echo json_encode(["ok" => true]);', $utf8NoBom)
    [IO.File]::WriteAllText((Join-Path $installDir 'public/index.php'), '<?php echo "original-live";', $utf8NoBom)
    [IO.File]::WriteAllText((Join-Path $installDir 'config/app.php'), '<?php return ["marker" => "live-config"];', $utf8NoBom)
    [IO.File]::WriteAllText((Join-Path $phpDir 'php-cgi.exe'), 'dummy', $ascii)
    [IO.File]::WriteAllText((Join-Path $installDir 'bootstrap.php'), '<?php \Netarium\Autoloader::register();', $ascii)
    [IO.File]::WriteAllText((Join-Path $installDir 'public/api.php'), '<?php', $ascii)
    [IO.File]::WriteAllText((Join-Path $installDir 'public/web.config'), '<configuration />', $ascii)

    $mockCommon = @'
. (Join-Path $PSScriptRoot 'deployment-common.ps1')
. (Join-Path $PSScriptRoot 'deployment-context.ps1')

function Add-TestEvent {
    param([string]$Name)
    [IO.File]::AppendAllText($env:NETARIUM_TEST_EVENTS, $Name + [Environment]::NewLine)
}

function Assert-Administrator { Add-TestEvent 'Assert-Administrator' }
function Assert-WebAdministration { Add-TestEvent 'Assert-WebAdministration' }

$script:lockAcquired = $false
function Get-Website {
    if ($env:NETARIUM_TEST_MODE -eq 'missing-site') { return }
    $root = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
    $siteId = if ($script:lockAcquired -and $env:NETARIUM_TEST_MODE -eq 'post-lock-drift') { 9 } else { 3 }
    $collection = @()
    if ($env:NETARIUM_TEST_BINDINGS) {
        foreach ($entry in ($env:NETARIUM_TEST_BINDINGS -split ';')) {
            if ($entry -match '\A([^/]+)/(.+)\z') {
                $collection += [pscustomobject]@{ protocol = $Matches[1]; bindingInformation = $Matches[2] }
            }
        }
    }
    $discovery = $env:NETARIUM_TEST_DISCOVER -eq '1'
    return [pscustomobject]@{ Name = $(if ($discovery) { 'Discovered site' } else { 'NetariumTest' })
        Id = $siteId; PhysicalPath = (Join-Path $root 'install/public')
        ApplicationPool = $(if ($discovery) { 'Discovered pool' } else { 'NetariumTestPool' })
        Bindings = @{ Collection = $collection } }
}
function Assert-NetariumMaintenanceRecoveryTarget { param($InstallRoot, $Maintenance) }
function Get-WebSiteState {
    param($Name, $ErrorAction)
    $state = if ($env:NETARIUM_TEST_SITE_STATE) { $env:NETARIUM_TEST_SITE_STATE } else { 'Stopped' }
    return @{ Value = $state }
}
function Get-WebAppPoolState {
    param($Name, $ErrorAction)
    $state = if ($env:NETARIUM_TEST_POOL_STATE) { $env:NETARIUM_TEST_POOL_STATE } else { 'Stopped' }
    return @{ Value = $state }
}
function Assert-NetariumVerificationConnection($Urls) {
    if ($env:NETARIUM_TEST_MODE -eq 'bad-transport') { throw 'Cannot reach IIS verification URL (test).' }
}
function Get-NetariumWebCollection {
    param($PSPath, $Filter)
    $cgi = if ($env:NETARIUM_TEST_MODE -eq 'post-lock-drift') {
        $cli = Get-Command php.exe -CommandType Application -ErrorAction Stop | Select-Object -First 1
        Join-Path (Split-Path -Parent $cli.Source) 'php-cgi.exe'
    } else {
        Join-Path (Split-Path -Parent (Split-Path -Parent $PSScriptRoot)) 'php\php-cgi.exe'
    }
    if ($Filter -like '*handlers*') { return [pscustomobject]@{ path = '*.php'; modules = 'FastCgiModule'; scriptProcessor = $cgi } }
    return [pscustomobject]@{ fullPath = $cgi; arguments = '' }
}

function Get-Service {
    param([string]$Name, [string]$ErrorAction)
    $status = if ($Name -eq 'WAS') { $env:NETARIUM_TEST_WAS } elseif ($Name -eq 'W3SVC') { $env:NETARIUM_TEST_W3SVC } else { $null }
    if ($status) {
        return [pscustomobject]@{ Name = $Name; Status = $status }
    }
    return $null
}

function Start-Service {
    param([string]$Name)
    Add-TestEvent "Start-Service:$Name"
    throw "Start-Service called unexpectedly: $Name"
}

function Assert-NetariumNoReparsePoint {
    param([string]$Path, [switch]$Recurse)
}

function Assert-NetariumArgon2Runtime {
    param([string]$PhpPath, [string]$ProbePath, [switch]$Cgi)
    Add-TestEvent 'Assert-NetariumArgon2Runtime'
    return $true
}

function Enter-NetariumMaintenanceLock {
    param([string]$InstallRoot)
    Add-TestEvent 'Enter-NetariumMaintenanceLock'
    $script:lockAcquired = $true
    $mem = New-Object System.IO.MemoryStream
    return [pscustomobject]@{ Stream = $mem; Paths = [pscustomobject]@{ Directory = $InstallRoot; Lock = 'mock.lock'; Journal = 'mock.journal' } }
}

function Get-IisState {
    param([string]$SiteName, [string]$ApplicationPoolName, [string]$PhpCgiPath)
    Add-TestEvent 'Get-IisState'
    if ($env:NETARIUM_TEST_MODE -eq 'iis-state-fail') {
        $opaqueDummy = 'OPAQUE_TEST_VALUE_SHOULD_NOT_LEAK'
        Invoke-TestSecretSink -Value 'OPAQUE_TEST_VALUE_SHOULD_NOT_LEAK'
    }
    return [pscustomobject]@{
        SiteExists = $true
        AppPoolExists = $true
        Site = [pscustomobject]@{
            ApplicationPool = $ApplicationPoolName
            PhysicalPath = (Join-Path (Split-Path -Parent (Split-Path -Parent $PhpCgiPath)) 'install\public')
            State = 'Stopped'
        }
        AppPool = [pscustomobject]@{ State = 'Stopped' }
    }
}

function Invoke-TestSecretSink {
    param([string]$Value)
    throw 'Property Value cannot be found on this object.'
}

function Assert-NetariumAppPoolIdentityIsolation {
    param([string]$ApplicationPoolName)
    Add-TestEvent 'Assert-NetariumAppPoolIdentityIsolation'
}

function Set-NetariumMaintenance {
    param([string]$SiteName, [string]$PublicRoot, [string]$ApplicationPoolName, $Lock)
    Add-TestEvent 'Set-NetariumMaintenance'
    $journalPath = Join-Path (Split-Path -Parent $PublicRoot) 'journal.json'
    $ownerPath = Join-Path (Split-Path -Parent $PublicRoot) 'owner.token'
    [IO.File]::WriteAllText($journalPath, '{}')
    [IO.File]::WriteAllText($ownerPath, 'mock-token')
    return [pscustomobject]@{
        PoolState = 'Stopped'
        SiteState = 'Stopped'
        Phase = 'blocked'
        File = (Join-Path $PublicRoot 'nonexistent-maint.json')
        Body = '{}'
        JournalPath = $journalPath
        OwnerPath = $ownerPath
    }
}

function Wait-NetariumMaintenanceReady { param($Maintenance, [string[]]$Urls) Add-TestEvent 'Wait-NetariumMaintenanceReady' }
function Wait-NetariumRequestDrain { param([string]$ApplicationPoolName, [int]$TimeoutSeconds) }
function Start-FullWorker { param([string]$PhpPath, [string]$InstallRoot) Add-TestEvent 'Start-FullWorker'; return $null }
function Invoke-FullWorker { param($Worker, [hashtable]$Request) return $null }
function Close-FullWorker { param($Worker) }
function Stop-NetariumSiteIfRunning { param([string]$SiteName) }
function Stop-NetariumAppPoolIfRunning { param([string]$ApplicationPoolName) }
function Save-NetariumMaintenanceJournal { param($Maintenance) }
function Remove-NetariumMaintenance { param($Maintenance) Add-TestEvent 'Remove-NetariumMaintenance' }
function Resume-NetariumMaintenanceState { param($Maintenance) }
function Complete-NetariumMaintenance { param($Maintenance) Add-TestEvent 'Complete-NetariumMaintenance' }

function New-NetariumSnapshot {
    param($RollbackRoot, $InstallRoot, $StorageDir, $SiteName, $ApplicationPoolName, $Stage, $PhpCgiPath, $DatabaseSchemaVersion, $IisState)
    Add-TestEvent 'New-NetariumSnapshot'
    return (Join-Path $RollbackRoot 'snap-001')
}

function Set-NetariumAcl {
    param($InstallRoot, $StorageDir, $ApplicationPoolName)
    Add-TestEvent 'Set-NetariumAcl'
    if ($env:NETARIUM_TEST_MODE -in @('post-snapshot-rollback-ok', 'post-snapshot-rollback-fail')) {
        throw 'Synthetic failure after snapshot.'
    }
}

function Restore-NetariumSnapshot {
    param($SnapshotPath, $InstallRoot, $StorageDir, [switch]$KeepIisStopped, [switch]$KeepRequestFiltering, [switch]$KeepDefaultDocument)
    Add-TestEvent 'Restore-NetariumSnapshot'
    if ($env:NETARIUM_TEST_MODE -eq 'post-snapshot-rollback-fail') {
        throw 'Synthetic rollback failure.'
    }
    return $null
}

function Invoke-NetariumProbe { param([string]$Url) }
function Remove-Item {
    param([string]$LiteralPath, [switch]$Recurse, [switch]$Force, $ErrorAction)
    if ($env:NETARIUM_TEST_MODE -eq 'staging-cleanup-fail' -and $LiteralPath -like '*.staging-*') {
        throw 'Synthetic failure removing staging.'
    }
    Microsoft.PowerShell.Management\Remove-Item @PSBoundParameters
}
'@
    [IO.File]::WriteAllText((Join-Path $scriptsDir 'full-backup-common.ps1'), $mockCommon, $ascii)

    Assert-Test -Name 'update.ps1 previews a discovered stopped installation without touching the live tree' -Condition {
        $cli = Join-Path $phpDir 'php.exe'
        [IO.File]::WriteAllText($cli, 'dummy', $ascii)
        try { $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'normal' -PlanOnly }
        finally { Remove-Item -LiteralPath $cli -Force }
        if ($res.ExitCode -ne 0) { throw $res.Output }
        return ($res.CompactOutput.Contains("Update source: $sourceDir") -and
            $res.CompactOutput -like '*Update target: site: Discovered site; pool: Discovered pool*' -and
            $res.CompactOutput -like '*will not be started for verification*' -and
            $res.Events -notcontains 'Assert-NetariumArgon2Runtime' -and
            $res.Events -notcontains 'Enter-NetariumMaintenanceLock' -and
            -not (Test-Path -LiteralPath ($installDir + '-rollback')))
    }

    Assert-Test -Name 'update.ps1 previews a discovered running installation with multiple bindings without mutating' -Condition {
        $cli = Join-Path $phpDir 'php.exe'
        [IO.File]::WriteAllText($cli, 'dummy', $ascii)
        try {
            $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'normal' -PlanOnly `
                -SiteState 'Started' -PoolState 'Started' -Bindings 'http/*:80:;http/[::1]:8081:'
        } finally { Remove-Item -LiteralPath $cli -Force }
        if ($res.ExitCode -ne 0) { throw $res.Output }
        return ($res.CompactOutput.Contains('Verification: http://127.0.0.1/') -and
            $res.CompactOutput.Contains('Maintenance verification: http://127.0.0.1/, http://[::1]:8081/') -and
            $res.CompactOutput -like '*Will stop IIS: site, application pool.*' -and
            $res.Events -notcontains 'Assert-NetariumArgon2Runtime' -and
            $res.Events -notcontains 'Enter-NetariumMaintenanceLock')
    }

    Assert-Test -Name 'update.ps1 cancels before lock and PHP checks when confirmation prompt is declined' -Condition {
        $cli = Join-Path $phpDir 'php.exe'
        [IO.File]::WriteAllText($cli, 'dummy', $ascii)
        try {
            $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'normal' -Discover -Interactive -StdinText "n`r`n"
        } finally { Remove-Item -LiteralPath $cli -Force }
        if ($res.ExitCode -ne 0) { throw $res.Output }
        $liveIndex = [IO.File]::ReadAllText((Join-Path $installDir 'public/index.php'))
        return ($res.CompactOutput -like '*Update cancelled.*' -and
            $res.Events -notcontains 'Assert-NetariumArgon2Runtime' -and
            $res.Events -notcontains 'Enter-NetariumMaintenanceLock' -and
            $liveIndex -ceq '<?php echo "original-live";')
    }

    Assert-Test -Name 'update.ps1 aborts before maintenance when IIS site identity drifts after lock acquisition' -Condition {
        $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'post-lock-drift' -Discover
        $liveIndex = [IO.File]::ReadAllText((Join-Path $installDir 'public/index.php'))
        return ($res.ExitCode -eq 1 -and
            $res.CompactOutput -like '*changed after discovery; rerun the operation.*' -and
            $res.Events -contains 'Enter-NetariumMaintenanceLock' -and
            $res.Events -notcontains 'Set-NetariumMaintenance' -and
            $res.Events -notcontains 'New-NetariumSnapshot' -and
            $liveIndex -ceq '<?php echo "original-live";')
    }

    Assert-Test -Name 'Explicit update refuses a failed transport before maintenance and live writes' -Condition {
        $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'bad-transport' `
            -SiteState 'Started' -PoolState 'Started' -Bindings 'http/*:80:'
        return ($res.ExitCode -eq 1 -and $res.CompactOutput -like '*Cannot reach IIS verification URL*' -and
            $res.Events -notcontains 'Set-NetariumMaintenance' -and $res.Events -notcontains 'New-NetariumSnapshot' -and
            [IO.File]::ReadAllText((Join-Path $installDir 'public/index.php')) -ceq '<?php echo "original-live";')
    }

    Assert-Test -Name 'Explicit update reports the missing IIS site before taking a lock' -Condition {
        $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'missing-site'
        return ($res.ExitCode -eq 1 -and $res.CompactOutput -like "*IIS site 'NetariumTest' was not found*" -and
            $res.CompactOutput -like '*-ApplicationPoolName*NetariumTestPool*' -and
            $res.Events -notcontains 'Enter-NetariumMaintenanceLock' -and $res.Events -notcontains 'Set-NetariumMaintenance')
    }

    Assert-Test -Name 'update.ps1 aborts before maintenance and mutation when W3SVC is stopped' -Condition {
        $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'normal' -WasStatus 'Running' -W3svcStatus 'Stopped'
        $liveIndex = [IO.File]::ReadAllText((Join-Path $installDir 'public/index.php'))
        $liveConfig = [IO.File]::ReadAllText((Join-Path $installDir 'config/app.php'))
        $compact = $res.CompactOutput
        return ($res.ExitCode -eq 1 -and
            $compact -like '*W3SVC*' -and
            $compact -like '*World Wide Web Publishing Service*' -and
            $compact -like '*Stopped*' -and
            $compact -like '*re-run update.ps1*' -and
            $compact -match 'Error location: .*update\.ps1:[0-9]+' -and
            $compact -like '*Script stack trace:*' -and
            $compact -like '*Assert-NetariumIisServicesRunning*' -and
            $res.Events -notcontains 'Enter-NetariumMaintenanceLock' -and
            $res.Events -notcontains 'Set-NetariumMaintenance' -and
            $res.Events -notcontains 'New-NetariumSnapshot' -and
            $res.Events -notcontains 'Start-Service:W3SVC' -and
            $liveIndex -ceq '<?php echo "original-live";' -and
            $liveConfig -ceq '<?php return ["marker" => "live-config"];')
    }

    Assert-Test -Name 'update.ps1 reports original location and stack trace without leaking command-line values' -Condition {
        $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'iis-state-fail' -WasStatus 'Running' -W3svcStatus 'Running'
        $compact = $res.CompactOutput
        return ($res.ExitCode -eq 1 -and
            $compact -like '*Update failed: Property Value cannot be found on this object.*' -and
            $compact -match 'Error location: .*full-backup-common\.ps1:[0-9]+' -and
            $compact -like '*Script stack trace:*' -and
            $compact -like '*Invoke-TestSecretSink*' -and
            $compact -like '*Get-IisState*' -and
            $res.Output -notlike '*OPAQUE_TEST_VALUE_SHOULD_NOT_LEAK*' -and
            $compact -notlike '*OPAQUE_TEST_VALUE_SHOULD_NOT_LEAK*')
    }

    Assert-Test -Name 'update.ps1 preserves rollback and exit code 1 while reporting failure location' -Condition {
        $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'post-snapshot-rollback-ok' -WasStatus 'Running' -W3svcStatus 'Running'
        $compact = $res.CompactOutput
        return ($res.ExitCode -eq 1 -and
            $res.Events -contains 'New-NetariumSnapshot' -and
            $res.Events -contains 'Restore-NetariumSnapshot' -and
            $compact -like '*Update failed; rollback completed from snapshot*Synthetic failure after snapshot.*' -and
            $compact -match 'Error location: .*full-backup-common\.ps1:[0-9]+' -and
            $compact -like '*Set-NetariumAcl*')
    }

    Assert-Test -Name 'update.ps1 reports both original and rollback error details when rollback fails' -Condition {
        $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'post-snapshot-rollback-fail' -WasStatus 'Running' -W3svcStatus 'Running'
        $compact = $res.CompactOutput
        return ($res.ExitCode -eq 1 -and
            $res.Events -contains 'Restore-NetariumSnapshot' -and
            $compact -like '*rollback failed: Synthetic rollback failure.*' -and
            $compact -like '*Original error: Synthetic failure after snapshot.*' -and
            $compact -match 'Original Error location: .*full-backup-common\.ps1:[0-9]+' -and
            $compact -match 'Rollback Error location: .*full-backup-common\.ps1:[0-9]+' -and
            $compact -like '*Original Script stack trace:*' -and
            $compact -like '*Rollback Script stack trace:*')
    }

    Assert-Test -Name 'Get-NetariumUpdatePhpCli prefers sibling php.exe next to CgiPath' -Condition {
        $updateAst = [System.Management.Automation.Language.Parser]::ParseFile((Join-Path $repoRoot 'scripts/update.ps1'), [ref]$null, [ref]$null)
        $fn = $updateAst.FindAll({ $args[0] -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $args[0].Name -eq 'Get-NetariumUpdatePhpCli' }, $true) | Select-Object -First 1
        Invoke-Expression $fn.Extent.Text
        $pairDir = Join-Path $sandbox 'php-pair'
        New-Item -ItemType Directory -Path $pairDir -Force | Out-Null
        $siblingCli = Join-Path $pairDir 'php.exe'
        $siblingCgi = Join-Path $pairDir 'php-cgi.exe'
        [IO.File]::WriteAllText($siblingCli, '')
        [IO.File]::WriteAllText($siblingCgi, '')
        (Get-NetariumUpdatePhpCli -CgiPath $siblingCgi) -ceq $siblingCli
    }

    Assert-Test -Name 'Assert-NetariumNoReparsePoint rejects a junction target' -Condition {
        $commonAst = [System.Management.Automation.Language.Parser]::ParseFile((Join-Path $repoRoot 'scripts/deployment-common.ps1'), [ref]$null, [ref]$null)
        foreach ($fnName in @('ConvertTo-NetariumAbsolutePath', 'Assert-NetariumNoReparsePoint')) {
            $fn = $commonAst.FindAll({ $args[0] -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $args[0].Name -eq $fnName }, $true) | Select-Object -First 1
            Invoke-Expression $fn.Extent.Text
        }
        $jTarget = Join-Path $sandbox 'junction-target'
        $jLink = Join-Path $sandbox 'junction-link'
        New-Item -ItemType Directory -Path $jTarget -Force | Out-Null
        New-Item -ItemType Junction -Path $jLink -Target $jTarget | Out-Null
        try {
            Assert-NetariumNoReparsePoint -Path $jLink
            return $false
        } catch {
            return $_.Exception.Message -like '*Reparse point is not allowed*'
        }
    }

    Assert-Test -Name 'Restore-NetariumSnapshot validates all target reparse points before mutating live data' -Condition {
        $commonAst = [System.Management.Automation.Language.Parser]::ParseFile((Join-Path $repoRoot 'scripts/deployment-common.ps1'), [ref]$null, [ref]$null)
        foreach ($fnName in @('ConvertTo-NetariumAbsolutePath', 'Assert-NetariumNoReparsePoint', 'New-NetariumPrivateDirectory', 'Restore-NetariumSnapshot')) {
            $fn = $commonAst.FindAll({ $args[0] -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $args[0].Name -eq $fnName }, $true) | Select-Object -First 1
            Invoke-Expression $fn.Extent.Text
        }
        function Set-NetariumPrivateAcl {
            param([string]$Path, [string]$ApplicationPoolName)
            if ($Path -ne $rbSnap) { throw 'Live ACL must not be touched on preflight failure' }
        }
        $rbSandbox = Join-Path $sandbox 'restore-preflight-test'
        $rbSnap = Join-Path $rbSandbox 'snap'
        $rbInstall = Join-Path $rbSandbox 'install'
        $rbStorage = Join-Path $rbSandbox 'storage'
        $rbJTarget = Join-Path $rbSandbox 'jtarget'
        $aclRoots = @((Join-Path $rbStorage 'temp'), (Join-Path $rbStorage 'logs'), (Join-Path $rbInstall 'config'))
        foreach ($d in (@((Join-Path $rbSnap 'program/public'), (Join-Path $rbInstall 'public'), $rbJTarget) + $aclRoots)) {
            New-Item -ItemType Directory -Path $d -Force | Out-Null
        }
        [IO.File]::WriteAllText((Join-Path $rbSnap 'manifest.json'), '{"Version":2,"AppPoolExists":false,"ProgramItems":["public"],"Iis":null}')
        [IO.File]::WriteAllText((Join-Path $rbSnap 'program/public/index.php'), 'restored')
        [IO.File]::WriteAllText((Join-Path $rbInstall 'public/index.php'), 'live-intact')
        foreach ($parent in $aclRoots) {
            $junction = Join-Path $parent 'bad-junction'
            New-Item -ItemType Junction -Path $junction -Target $rbJTarget | Out-Null
            try {
                Restore-NetariumSnapshot -SnapshotPath $rbSnap -InstallRoot $rbInstall -StorageDir $rbStorage -KeepIisStopped | Out-Null
                return $false
            } catch {
                if ($_.Exception.Message -notlike '*Reparse point is not allowed*') { throw }
            } finally {
                [IO.Directory]::Delete($junction)
            }
            if ([IO.File]::ReadAllText((Join-Path $rbInstall 'public/index.php')) -cne 'live-intact') { return $false }
        }
        return $true
    }

    Assert-Test -Name 'update.ps1 rejects unsafe SiteName via ValidatePattern' -Condition {
        $errFile = Join-Path $sandbox 'validate-pattern-stderr.log'
        $outFile = Join-Path $sandbox 'validate-pattern-stdout.log'
        $p = Start-Process -FilePath 'powershell.exe' -ArgumentList @(
            '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass',
            '-File', ('"' + (Join-Path $repoRoot 'scripts/update.ps1') + '"'),
            '-SourcePath', ('"' + $sandbox + '"'),
            '-InstallRoot', ('"' + $sandbox + '"'),
            '-SiteName', '../bad',
            '-ApplicationPoolName', 'Netarium',
            '-PhpCgiPath', 'C:\php\php-cgi.exe',
            '-VerificationUrl', 'http://localhost/'
        ) -NoNewWindow -Wait -PassThru -RedirectStandardOutput $outFile -RedirectStandardError $errFile
        $errOutput = if (Test-Path -LiteralPath $errFile -PathType Leaf) { [IO.File]::ReadAllText($errFile) } else { '' }
        ($p.ExitCode -ne 0) -and ($errOutput -like '*ValidatePattern*' -or $errOutput -like '*SiteName*')
    }

    Assert-Test -Name 'Staging cleanup failure preserves a successful update' -Condition {
        $res = Invoke-SandboxUpdate -SandboxDir $sandbox -Mode 'staging-cleanup-fail'
        if ($res.ExitCode -ne 0 -or $res.Events -contains 'Restore-NetariumSnapshot' -or
            $res.CompactOutput -notlike '*staging directory could not be removed*') { throw $res.Output }
        return $true
    }
} finally {
    if (Test-Path -LiteralPath $sandbox) {
        Remove-Item -LiteralPath $sandbox -Recurse -Force -ErrorAction SilentlyContinue
    }
}

Write-Host "`nAll $testsRun update.ps1 tests passed ($testsPassed/$testsRun)." -ForegroundColor Green
exit 0
