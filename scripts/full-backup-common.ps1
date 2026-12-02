Set-StrictMode -Version Latest
. (Join-Path $PSScriptRoot 'deployment-common.ps1')
. (Join-Path $PSScriptRoot 'deployment-context.ps1')

function Resolve-FullDeploymentTarget {
    param($Arguments, [string]$PhpPath)
    Assert-WebAdministration
    foreach ($name in @('WAS', 'W3SVC')) {
        $service = Get-Service -Name $name -ErrorAction SilentlyContinue
        if (-not $service -or $service.Status -ne 'Running') { throw "Start IIS service '$name' before continuing." }
    }
    $target = Get-NetariumDeploymentContext @Arguments
    if ($target -and $PhpPath -and (Resolve-FullPhpPath $PhpPath) -ine $target.PhpPath) {
        throw '-PhpPath does not match the CLI paired with the IIS PHP handler.'
    }
    return $target
}

function Assert-FullDeploymentTarget {
    param($Target, [string[]]$VerificationUrl, [switch]$Explicit)
    $arguments = @{
        SiteName = $Target.SiteName; InstallRoot = $Target.InstallRoot; ApplicationPoolName = $Target.ApplicationPoolName
        MaintenanceVerificationUrl = $VerificationUrl
    }
    $current = if ($Explicit) { Get-NetariumExplicitDeploymentTarget @arguments }
        else { Get-NetariumDeploymentContext @arguments -PhpCgiPath $Target.PhpCgiPath -NonInteractive }
    Assert-NetariumDeploymentTargetUnchanged $Target $current
}

function Assert-FullWorkspace {
    param([string]$Path, [string]$InstallRoot = '', [object[]]$Sites = @(Get-Website -ErrorAction Stop), [switch]$ReadOnly)
    $work = [IO.Path]::GetFullPath($Path)
    $root = [IO.Path]::GetPathRoot($work)
    if ($work.TrimEnd('\') -ieq $root.TrimEnd('\')) { throw 'Workspace cannot be a filesystem root.' }
    if ($root -notmatch '\A[A-Za-z]:\\\z' -or [IO.DriveInfo]::new($root).DriveType -ne [IO.DriveType]::Fixed) {
        throw 'Workspace requires a local fixed disk.'
    }
    $work = Assert-FullPath $work
    foreach ($site in $Sites) {
        $public = [Environment]::ExpandEnvironmentVariables([string]$site.PhysicalPath)
        # Only compare absolute paths. Percent characters can be part of a literal directory name.
        if ($public -match '\A(?:[A-Za-z]:[\\/]|\\\\)' -and (Test-NetariumPathOverlap $work $public)) {
            throw 'Workspace overlaps an IIS public root'
        }
    }
    if ($InstallRoot -and (Test-NetariumPathOverlap $work $InstallRoot)) { throw 'Workspace must be outside InstallRoot' }
    if (-not $ReadOnly -and (Test-Path -LiteralPath $work)) {
        if (-not (Test-Path -LiteralPath $work -PathType Container)) { throw 'Workspace must be a directory.' }
        $acl = Get-Acl -LiteralPath $work
        $administrators = 'S-1-5-32-544'
        $sidType = [Security.Principal.SecurityIdentifier]
        $rules = $acl.GetAccessRules($true, $true, $sidType)
        if (-not $acl.AreAccessRulesProtected -or $acl.GetOwner($sidType).Value -ne $administrators -or
            @($rules | Where-Object { $_.IdentityReference.Value -notin @('S-1-5-18', $administrators) }).Count) {
            throw 'Existing workspace is not private. Specify a new dedicated path or reuse a Netarium workspace.'
        }
    }
    return $work
}

function Assert-FullPath {
    param([string]$Path)
    $p = [IO.Path]::GetFullPath($Path)
    if ($p.StartsWith('\\')) { throw 'Full backup requires local fixed disks, not UNC paths.' }
    $current = $p
    while ($current) {
        if (Test-Path -LiteralPath $current) {
            $item = Get-Item -LiteralPath $current -Force
            if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "Reparse point rejected: $current" }
        }
        $parent = Split-Path -Parent $current
        if ($parent -eq $current) { break }
        $current = $parent
    }
    if (Test-Path -LiteralPath $p -PathType Container) {
        foreach ($item in @(Get-ChildItem -LiteralPath $p -Force -Recurse)) {
            if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "Reparse point rejected: $($item.FullName)" }
        }
    }
    return $p
}

function Resolve-FullPhpPath {
    param([string]$PhpPath)
    if ([string]::IsNullOrWhiteSpace($PhpPath)) {
        throw 'PHP CLI executable not found. Specify -PhpPath C:\php\php.exe or add php.exe to PATH.'
    }
    $command = Get-Command -Name $PhpPath -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($null -eq $command -or [string]::IsNullOrWhiteSpace([string]$command.Source)) {
        throw "PHP CLI executable not found: $PhpPath. Specify the installed php.exe with -PhpPath C:\php\php.exe, or add php.exe to PATH."
    }
    return [string]$command.Source
}

function Start-FullWorker {
    param([string]$PhpPath, [string]$InstallRoot)
    $info = New-Object Diagnostics.ProcessStartInfo
    $resolvedPhp = Resolve-FullPhpPath $PhpPath
    $info.FileName = $resolvedPhp
    $helper = Join-Path $PSScriptRoot 'full-backup-helper.php'
    if ($helper.Contains('"') -or $InstallRoot.Contains('"')) { throw 'Invalid worker argument' }
    $info.Arguments = '"' + $helper + '" "' + $InstallRoot.TrimEnd('\') + '"'
    $info.UseShellExecute = $false
    $info.CreateNoWindow = $true
    $info.RedirectStandardInput = $true
    $info.RedirectStandardOutput = $true
    $info.StandardOutputEncoding = New-Object System.Text.UTF8Encoding($false)
    $process = New-Object Diagnostics.Process
    $process.StartInfo = $info
    try {
        if (-not $process.Start()) { throw 'Cannot start PHP helper' }
    } catch [System.ComponentModel.Win32Exception] {
        $process.Dispose()
        throw "Cannot start PHP CLI at $resolvedPhp. Check -PhpPath and execute permissions: $($_.Exception.Message)"
    }
    return $process
}

function Invoke-FullWorker {
    param($Worker, [hashtable]$Request)
    $Worker.StandardInput.WriteLine(($Request | ConvertTo-Json -Compress -Depth 20))
    $Worker.StandardInput.Flush()
    $line = $Worker.StandardOutput.ReadLine()
    if ($null -eq $line) { throw 'PHP helper terminated unexpectedly' }
    $response = $line | ConvertFrom-Json
    if (-not $response.ok) { throw $response.error }
    return $response.result
}

function Close-FullWorker {
    param($Worker)
    if ($null -ne $Worker) {
        $Worker.StandardInput.Close()
        if (-not $Worker.WaitForExit(10000)) { $Worker.Kill(); $Worker.WaitForExit() }
        $Worker.Dispose()
    }
}

function Get-FullContext {
    param($Worker, [string]$InstallRoot, [string]$SiteName, [string]$ApplicationPoolName, [string]$WorkRoot,
        [switch]$RequireOutsideInstallRoot)
    Assert-Administrator
    Assert-WebAdministration
    Assert-NetariumAppPoolIdentityIsolation -ApplicationPoolName $ApplicationPoolName
    $root = Assert-FullPath $InstallRoot
    $sites = @(Get-Website -ErrorAction Stop)
    $workspaceBoundary = if ($RequireOutsideInstallRoot) { $root }
    $work = Assert-FullWorkspace -Path $WorkRoot -InstallRoot $workspaceBoundary -Sites $sites -ReadOnly
    $config = Invoke-FullWorker $Worker @{ command = 'config' }
    $targets = @([string]$config.db_file, [string]$config.floor_plan_directory, [string]$config.device_image_directory)
    foreach ($path in @($targets + @([string]$config.operation_lock_file, (Join-Path $config.storage_dir 'sessions')))) { Assert-FullPath $path | Out-Null }
    for ($i = 0; $i -lt $targets.Count; $i++) {
        for ($j = $i + 1; $j -lt $targets.Count; $j++) {
            if (Test-NetariumPathOverlap $targets[$i] $targets[$j]) { throw 'Data targets overlap' }
        }
        if (Test-NetariumPathOverlap $work $targets[$i]) { throw 'Workspace overlaps live data' }
    }
    if (Test-NetariumPathOverlap $work (Join-Path $root 'public')) { throw 'Workspace must be outside public root' }
    foreach ($site in $sites) {
        if ([string]$site.Name -ne $SiteName -and [string]$site.ApplicationPool -eq $ApplicationPoolName) { throw 'Application pool is shared by another site' }
    }
    $state = Get-IisState -SiteName $SiteName -ApplicationPoolName $ApplicationPoolName
    $siteMatches = $state.SiteExists -and $state.AppPoolExists -and
        ($state.Site.ApplicationPool -eq $ApplicationPoolName) -and
        ([IO.Path]::GetFullPath([Environment]::ExpandEnvironmentVariables($state.Site.PhysicalPath)).TrimEnd('\') -ieq (Join-Path $root 'public').TrimEnd('\'))
    if (-not $siteMatches) { throw 'Site/pool/install root mismatch' }
    if ($state.Site.State -notin @('Started', 'Stopped') -or $state.AppPool.State -notin @('Started', 'Stopped')) { throw 'IIS is transitioning' }
    $state.Site.PhysicalPath = Join-Path $root 'public'
    if (-not (Test-Path -LiteralPath $work)) {
        New-Item -ItemType Directory -Path $work -ErrorAction Stop | Out-Null
        Set-NetariumPrivateAcl $work
    } else {
        Assert-FullWorkspace -Path $work -InstallRoot $workspaceBoundary -Sites $sites | Out-Null
    }
    return [pscustomobject]@{ Config = $config; State = $state; WorkRoot = $work; Targets = $targets; Maintenance = $null }
}

function Stop-FullSite {
    param($Context, $Worker, $Lock, [string[]]$VerificationUrl, [int]$DrainTimeoutSeconds = 120)
    $Context.Maintenance = Set-NetariumMaintenance -SiteName $Context.State.SiteName -PublicRoot $Context.State.Site.PhysicalPath -ApplicationPoolName $Context.State.ApplicationPoolName -Lock $Lock
    Wait-NetariumMaintenanceReady $Context.Maintenance $VerificationUrl
    # Zero active IIS requests is server-side drainage, not client receipt evidence.
    if ($Context.Maintenance.PoolState -eq 'Started') { Wait-NetariumRequestDrain $Context.State.ApplicationPoolName -TimeoutSeconds $DrainTimeoutSeconds }
    Invoke-FullWorker $Worker @{ command = 'lock' } | Out-Null
    Stop-NetariumSiteIfRunning $Context.State.SiteName
    Stop-NetariumAppPoolIfRunning $Context.State.ApplicationPoolName
    $Context.Maintenance.Phase = 'mutating'
    Save-NetariumMaintenanceJournal $Context.Maintenance
}

function Resume-FullSite {
    param($Context)
    if ($null -ne $Context.Maintenance) {
        Complete-NetariumMaintenance $Context.Maintenance
        $Context.Maintenance = $null
    }
}

function Assert-FullSpace {
    param([string]$Path, [long]$Bytes)
    $drive = New-Object IO.DriveInfo ([IO.Path]::GetPathRoot([IO.Path]::GetFullPath($Path)))
    if ($drive.AvailableFreeSpace -lt ($Bytes + 64MB)) { throw "Insufficient disk space: $Path (required $($Bytes + 64MB) bytes)" }
}

function Copy-FullImages {
    param([string]$Source, [string]$Destination, [switch]$IgnoreFloorPlanTempFiles, [switch]$IgnoreDeviceImageTempFiles)
    New-NetariumPrivateDirectory $Destination
    if (Test-Path -LiteralPath $Source) {
        Assert-FullPath $Source | Out-Null
        foreach ($item in @(Get-ChildItem -LiteralPath $Source -Force)) {
            if ($item.PSIsContainer) { throw 'Unexpected image subdirectory' }
            if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Unexpected image reparse point' }
            if ($IgnoreFloorPlanTempFiles -and $item.Name -cmatch '\A\.tmp-[0-9a-f]{32}\.(png|jpg)\z') { continue }
            if ($IgnoreDeviceImageTempFiles -and $item.Name -cmatch '\A(?:proc_img_(?:[0-9a-v]{13})?[A-Za-z0-9]{6}|pro[0-9A-Fa-f]{1,4}\.tmp)\z') { continue }
            Copy-Item -LiteralPath $item.FullName -Destination $Destination -ErrorAction Stop
        }
    }
}

function Assert-FullSidecars {
    param([string]$DbPath)
    foreach ($suffix in @('-wal', '-shm', '-journal')) {
        if (Test-Path -LiteralPath ($DbPath + $suffix)) { throw "SQLite sidecar remains; inspect/checkpoint under maintenance before restore: $DbPath$suffix" }
    }
}
