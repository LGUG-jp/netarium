[CmdletBinding()]
param(
    [ValidateNotNullOrEmpty()][string]$InstallRoot,
    [ValidateNotNullOrEmpty()][string]$SiteName,
    [ValidateNotNullOrEmpty()][string]$ApplicationPoolName,
    [ValidateNotNullOrEmpty()][string]$Archive,
    [ValidateNotNullOrEmpty()][string]$WorkRoot,
    [string]$PhpPath = 'php.exe',
    [long]$MaxExpandedBytes = 107374182400,
    [int]$MaxFiles = 100000,
    # One safe site-root URL for each binding; only required when site and pool started.
    [string[]]$VerificationUrl = @(),
    [int]$DrainTimeoutSeconds = 120,
    [switch]$NonInteractive,
    [switch]$PlanOnly
)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'full-backup-common.ps1')
$worker = $null; $context = $null; $stopped = $false; $safeToResume = $true; $stage = $null
$placements = @(); $succeeded = $false
$maintenanceLock = $null

function Select-FullRestoreArchive {
    param([string]$BackupDirectory, [string]$InstallRoot = '')
    $directory = Assert-FullWorkspace $BackupDirectory $InstallRoot -ReadOnly
    $files = @(if (Test-Path -LiteralPath $directory -PathType Container) {
        Get-ChildItem -LiteralPath $directory -Filter '*.zip' -File | Sort-Object LastWriteTimeUtc -Descending
    })
    if ($files.Count -eq 0) {
        Write-Host "No backup ZIP files found in $directory."
    } else {
        for ($i = 0; $i -lt $files.Count; $i++) {
            Write-Host ('[{0}] {1:u}  {2} bytes  {3}' -f ($i + 1), $files[$i].LastWriteTimeUtc, $files[$i].Length, $files[$i].FullName)
        }
    }
    do {
        $answer = Read-NetariumPrompt 'Select a backup number, enter a ZIP path, or press Enter to cancel'
        if ([string]::IsNullOrWhiteSpace($answer)) { return }
        $trimmed = $answer.Trim()
        $number = 0
        if (-not [int]::TryParse($trimmed, [ref]$number)) {
            $path = $trimmed.Trim('"')
            if ([string]::IsNullOrWhiteSpace($path)) { return }
            return $path
        }
        if ($number -ge 1 -and $number -le $files.Count) { return $files[$number - 1].FullName }
    } while ($true)
}
try {
    Assert-Administrator
    if ($MaxExpandedBytes -le 0 -or $MaxFiles -le 0) { throw 'Invalid archive limits' }
    if ($NonInteractive -and -not $Archive) { throw 'Non-interactive restore requires -Archive.' }
    $sources = [ordered]@{
        InstallRoot = 'detected'; SiteName = 'detected'; ApplicationPoolName = 'detected'
        PhpPath = 'default'; WorkRoot = 'default'; Archive = 'selected'; VerificationUrl = ''
        MaxExpandedBytes = 'default'; MaxFiles = 'default'; DrainTimeoutSeconds = 'default'
    }
    $useDiscovery = -not ($InstallRoot -and $SiteName -and $ApplicationPoolName -and $Archive -and $WorkRoot)
    $target = if ($useDiscovery) {
        $discoveryArgs = @{
            SiteName = $SiteName; InstallRoot = $InstallRoot; ApplicationPoolName = $ApplicationPoolName
            MaintenanceVerificationUrl = $VerificationUrl; NonInteractive = $NonInteractive
        }
        $explicitPhp = if ($PSBoundParameters.ContainsKey('PhpPath')) { $PhpPath }
        Resolve-FullDeploymentTarget $discoveryArgs $explicitPhp
    } else {
        Get-NetariumExplicitDeploymentTarget $SiteName (Assert-FullPath $InstallRoot) $ApplicationPoolName `
            -MaintenanceVerificationUrl $VerificationUrl
    }
    if (-not $target) { Write-NetariumOperationResult 'Restore' 'cancelled'; return }
    $InstallRoot = $target.InstallRoot
    $SiteName = $target.SiteName
    $ApplicationPoolName = $target.ApplicationPoolName
    if ($useDiscovery) {
        $PhpPath = $target.PhpPath
        $sources['PhpPath'] = 'detected'
    }
    $PhpPath = Resolve-FullPhpPath $PhpPath
    $VerificationUrl = @($target.MaintenanceVerificationUrl)
    if ($target.Running) { $sources['VerificationUrl'] = 'detected' }
    if (-not $WorkRoot) { $WorkRoot = $InstallRoot + '-work' }
    $workspaceBoundary = if ($useDiscovery) { $InstallRoot }
    $WorkRoot = Assert-FullWorkspace $WorkRoot $workspaceBoundary
    if (-not $Archive) {
        $selectedArchive = Select-FullRestoreArchive ($InstallRoot + '-backups') $InstallRoot
        if (-not $selectedArchive) { Write-NetariumOperationResult 'Restore' 'cancelled'; return }
        $Archive = $selectedArchive
    }
    $archivePath = Assert-FullPath $Archive
    if (-not (Test-Path -LiteralPath $archivePath -PathType Leaf)) { throw 'Restore archive not found. Specify an existing ZIP file with -Archive.' }
    Write-NetariumOperationTarget 'Restore' $SiteName $ApplicationPoolName $InstallRoot
    Write-Host "PHP CLI: $PhpPath; work directory: $WorkRoot; archive: $archivePath"
    Write-NetariumParameterSources -Fields $sources -Explicit @($PSBoundParameters.Keys)
    Write-FullMaintenancePlan $target $VerificationUrl
    Write-Host 'Restore replaces the database, floor plans and device images.'
    if ($PlanOnly) { Write-NetariumOperationResult 'Restore' 'previewed'; return }
    if ($useDiscovery -and -not $NonInteractive -and (Read-NetariumPrompt 'Replace live data with this backup? [y/N]') -ine 'y') {
        Write-NetariumOperationResult 'Restore' 'cancelled'
        return
    }
    $maintenanceLock = Enter-NetariumMaintenanceLock $InstallRoot
    Assert-FullDeploymentTarget $target $VerificationUrl -Explicit:(-not $useDiscovery)
    if ($target.Running) { Assert-NetariumVerificationConnection -Urls $VerificationUrl }
    $archivePath = Assert-FullPath $archivePath
    $worker = Start-FullWorker $PhpPath (Assert-FullPath $InstallRoot)
    $context = Get-FullContext $worker $InstallRoot $SiteName $ApplicationPoolName $WorkRoot -RequireOutsideInstallRoot:$useDiscovery
    foreach ($dataPath in $context.Targets) { if (Test-NetariumPathOverlap $archivePath $dataPath) { throw 'Archive overlaps live data' } }
    $stage = Join-Path $context.WorkRoot ([Guid]::NewGuid().ToString('N'))
    New-NetariumPrivateDirectory $stage
    # Protect a private copy; archive cannot change between preflight and extraction.
    Copy-Item -LiteralPath $archivePath -Destination (Join-Path $stage 'input.zip')
    Set-NetariumPrivateAcl (Join-Path $stage 'input.zip')
    $payload = Join-Path $stage 'payload'
    New-NetariumPrivateDirectory $payload
    $manifest = Invoke-FullWorker $worker @{ command = 'extract'; archive = (Join-Path $stage 'input.zip'); root = $payload; max_bytes = $MaxExpandedBytes; max_files = $MaxFiles }
    $logical = @('db/data.sqlite', 'floorplans', 'device_images')
    # Same-volume sibling staging makes placement/rollback renames independent of copying.
    for ($i = 0; $i -lt $context.Targets.Count; $i++) {
        $dataPath = [IO.Path]::GetFullPath($context.Targets[$i])
        $parent = Split-Path -Parent $dataPath
        Assert-FullSpace $parent ([long]$manifest.total_bytes * 2)
        if (-not (Test-Path -LiteralPath $parent)) {
            New-NetariumPrivateDirectory $parent
            Set-NetariumPrivateAcl -Path $parent -ApplicationPoolName $ApplicationPoolName
        }
        $token = [Guid]::NewGuid().ToString('N')
        $container = Join-Path $parent ('.netarium-stage-' + $token)
        New-NetariumPrivateDirectory $container
        $new = Join-Path $container 'new'
        $old = Join-Path $container 'old'
        $p = [pscustomobject]@{ Target = $dataPath; Container = $container; New = $new; Old = $old; Saved = $false; Installed = $false }
        $placements += $p
        Copy-Item -LiteralPath (Join-Path $payload $logical[$i]) -Destination $new -Recurse
        Assert-FullPath $new | Out-Null
    }
    Assert-FullDeploymentTarget $target $VerificationUrl -Explicit:(-not $useDiscovery)
    $stopped = $true
    $timer = [Diagnostics.Stopwatch]::StartNew()
    Stop-FullSite $context $worker $maintenanceLock $VerificationUrl $DrainTimeoutSeconds
    Invoke-FullWorker $worker @{ command = 'checkpoint' } | Out-Null
    Assert-FullSidecars $context.Config.db_file
    $safeToResume = $false
    try {
        foreach ($p in $placements) {
            Assert-FullPath $p.Target | Out-Null
            if (Test-Path -LiteralPath $p.Target) { Move-Item -LiteralPath $p.Target -Destination $p.Old; $p.Saved = $true }
            Move-Item -LiteralPath $p.New -Destination $p.Target; $p.Installed = $true
            Set-NetariumPrivateAcl $p.Target -ApplicationPoolName $ApplicationPoolName
            if (Test-Path -LiteralPath $p.Target -PathType Container) {
                foreach ($file in @(Get-ChildItem -LiteralPath $p.Target -File -Force)) { Set-NetariumPrivateAcl $file.FullName -ApplicationPoolName $ApplicationPoolName }
            }
        }
        # This is the app-specific directory, never PHP's shared session.save_path.
        $sessions = Join-Path $context.Config.storage_dir 'sessions'
        Assert-FullPath $sessions | Out-Null
        if (Test-Path -LiteralPath $sessions) {
            foreach ($file in @(Get-ChildItem -LiteralPath $sessions -Force)) {
                if (($file.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0 -or $file.PSIsContainer -or $file.Name -notmatch '^sess_[A-Za-z0-9,-]+$') {
                    throw 'Unexpected app session entry; keep site stopped and inspect'
                }
                Remove-Item -LiteralPath $file.FullName -Force -ErrorAction Stop
            }
        }
        $csvImportDir = Join-Path $context.Config.storage_dir 'db\csv-import'
        if (Test-Path -LiteralPath $csvImportDir -PathType Container) {
            Assert-FullPath $csvImportDir | Out-Null
            foreach ($entry in @(Get-ChildItem -LiteralPath $csvImportDir -Filter '*.json' -File -Force)) {
                if (($entry.Attributes -band [IO.FileAttributes]::ReparsePoint) -eq 0 -and $entry.Name -cmatch '\A[a-f0-9]{64}\.json\z') {
                    Remove-Item -LiteralPath $entry.FullName -Force -ErrorAction SilentlyContinue
                }
            }
        }
        $oldStorage = $env:NETARIUM_STORAGE_DIR; $oldDb = $env:NETARIUM_DB_FILE
        try {
            $env:NETARIUM_STORAGE_DIR = [string]$context.Config.storage_dir
            $env:NETARIUM_DB_FILE = [string]$context.Config.db_file
            $checkOutput = & $PhpPath (Join-Path $InstallRoot 'scripts/check-install.php') --app-root $InstallRoot --storage-dir ([string]$context.Config.storage_dir) --db-file ([string]$context.Config.db_file) --allow-orphan-images
            if ($LASTEXITCODE -ne 0) { throw "Post-placement installation check failed: $checkOutput" }
        } finally { $env:NETARIUM_STORAGE_DIR = $oldStorage; $env:NETARIUM_DB_FILE = $oldDb }
        $safeToResume = $true
        $succeeded = $true
    } catch {
        $failure = $_
        try {
            # First remove any WAL generated by post-install checks, only for the new DB.
            if ($placements[0].Installed) {
                foreach ($suffix in @('-wal', '-shm', '-journal')) {
                    $sidecar = $context.Config.db_file + $suffix
                    Assert-FullPath $sidecar | Out-Null
                    if (Test-Path -LiteralPath $sidecar) { Remove-Item -LiteralPath $sidecar -Force }
                }
            }
            foreach ($p in $placements) {
                if ($p.Installed -and (Test-Path -LiteralPath $p.Target)) { Remove-Item -LiteralPath $p.Target -Recurse -Force }
                if ($p.Saved) { Move-Item -LiteralPath $p.Old -Destination $p.Target }
            }
            $safeToResume = $true
        } catch { throw "Restore failed: $($failure.Exception.Message). Rollback failed: $($_.Exception.Message). Site/pool remain stopped; protected rollback files: $($placements.Container -join ', ')" }
        throw $failure
    }
    Invoke-FullWorker $worker @{ command = 'unlock' } | Out-Null
    Resume-FullSite $context
    $stopped = $false; $timer.Stop()
    $result = [pscustomobject]@{ Restored = $true; Files = $manifest.file_count; Bytes = $manifest.total_bytes; StopSeconds = $timer.Elapsed.TotalSeconds }
} catch {
    Write-NetariumOperationResult 'Restore' 'failed'
    throw
} finally {
    try {
        Close-FullWorker $worker; $worker = $null
        if ($context -and $context.Maintenance) {
            if ($safeToResume) { Resume-FullSite $context }
            else {
                Stop-NetariumSiteIfRunning $SiteName
                Stop-NetariumAppPoolIfRunning $ApplicationPoolName
            }
        }
    }
    finally {
        Close-FullWorker $worker
        if ($safeToResume) {
            foreach ($p in $placements) { if (Test-Path -LiteralPath $p.Container) { Remove-Item -LiteralPath $p.Container -Recurse -Force } }
            if ($stage -and (Test-Path -LiteralPath $stage)) { Remove-Item -LiteralPath $stage -Recurse -Force }
        }
        if ($maintenanceLock) { $maintenanceLock.Stream.Dispose() }
    }
}
Write-NetariumOperationResult 'Restore' 'completed'
$result
