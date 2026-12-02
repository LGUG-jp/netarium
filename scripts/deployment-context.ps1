# Read-only IIS discovery. Callers load deployment-common.ps1 and check elevation and IIS first.
function ConvertFrom-NetariumIisPath {
    param([string]$Path)
    $expanded = [Environment]::ExpandEnvironmentVariables($Path)
    if ($expanded -notmatch '\A[A-Za-z]:[\\/]' -or $expanded -match '%[^%]+%') { return }
    return ConvertTo-NetariumAbsolutePath $expanded
}

function Select-NetariumDeploymentSite {
    param([object[]]$Sites, [string]$SiteName, [string]$InstallRoot, [switch]$NonInteractive)

    $requestedRoot = if ($InstallRoot) { ConvertTo-NetariumAbsolutePath $InstallRoot }
    $candidates = @(foreach ($site in $Sites) {
        if ($SiteName -and $site.Name -ine $SiteName) { continue }
        $public = ConvertFrom-NetariumIisPath ([string]$site.PhysicalPath)
        if (-not $public -or (Split-Path -Leaf $public) -ine 'public') { continue }
        $root = Split-Path -Parent $public
        if ($root -notmatch '\A[A-Za-z]:[\\/].' -or ($requestedRoot -and $root -ine $requestedRoot)) { continue }
        $path = Join-Path $root 'bootstrap.php'
        try {
            if (-not (Test-Path -LiteralPath $path -PathType Leaf -ErrorAction Stop)) { continue }
            Assert-NetariumNoReparsePoint $path
            if (-not (Select-String -LiteralPath $path -SimpleMatch '\Netarium\Autoloader::register();' -Quiet -ErrorAction Stop)) { continue }
            $complete = $true
            foreach ($marker in @('config/app.php', 'public/web.config', 'public/api.php')) {
                $path = Join-Path $root $marker
                Assert-NetariumNoReparsePoint $path
                if (-not (Test-Path -LiteralPath $path -PathType Leaf -ErrorAction Stop)) { $complete = $false; break }
            }
        } catch {
            throw "Cannot check '$path' for IIS site '$($site.Name)' during discovery: $($_.Exception.Message) Specify -SiteName or -InstallRoot if this site is unrelated."
        }
        if (-not $complete) { continue }
        [pscustomobject]@{ Site = $site; InstallRoot = $root; PublicRoot = $public }
    })
    if ($candidates.Count -eq 0) { throw 'No Netarium installation matches the IIS site and InstallRoot. Check the site, physical path and installation files.' }
    if ($candidates.Count -eq 1) { return $candidates[0] }
    if ($NonInteractive) { throw 'Multiple Netarium installations found. Specify -SiteName or -InstallRoot.' }
    for ($i = 0; $i -lt $candidates.Count; $i++) {
        Write-Host ('[{0}] {1} - {2}' -f ($i + 1), $candidates[$i].Site.Name, $candidates[$i].InstallRoot)
    }
    do {
        $answer = Read-NetariumPrompt 'Select an IIS site (0 to cancel)'
        if (-not $answer -or $answer -eq '0') { return }
        $number = 0
        if ([int]::TryParse($answer, [ref]$number) -and $number -ge 1 -and $number -le $candidates.Count) {
            return $candidates[$number - 1]
        }
    } while ($true)
}

function Get-NetariumDeploymentPhp {
    param([string]$SiteName, [string]$PhpCgiPath)

    $handlers = @(Get-NetariumWebCollection -PSPath "IIS:\Sites\$SiteName" -Filter 'system.webServer/handlers/add' |
        Where-Object { [string]$_.path -eq '*.php' })
    if ($handlers.Count -ne 1 -or [string]$handlers[0].modules -ine 'FastCgiModule' -or
        [string]$handlers[0].scriptProcessor -match '\|') {
        throw 'Expected one effective PHP FastCGI handler without arguments. Check IIS Handler Mappings.'
    }
    $cgi = ConvertFrom-NetariumIisPath ([string]$handlers[0].scriptProcessor)
    if (-not $cgi -or (Split-Path -Leaf $cgi) -ine 'php-cgi.exe') { throw 'The IIS PHP handler must point to a local php-cgi.exe.' }
    if ($PhpCgiPath -and (ConvertTo-NetariumAbsolutePath $PhpCgiPath) -ine $cgi) { throw '-PhpCgiPath does not match the effective IIS PHP handler.' }
    $apps = @(Get-NetariumWebCollection -PSPath 'MACHINE/WEBROOT/APPHOST' -Filter 'system.webServer/fastCgi/application' |
        Where-Object { (ConvertFrom-NetariumIisPath ([string]$_.fullPath)) -ieq $cgi -and -not [string]$_.arguments })
    if ($apps.Count -ne 1) { throw 'No unique FastCGI application matches the effective PHP handler.' }
    $cli = Join-Path (Split-Path -Parent $cgi) 'php.exe'
    foreach ($path in @($cgi, $cli)) {
        Assert-NetariumNoReparsePoint $path
        if (-not (Test-Path -LiteralPath $path -PathType Leaf)) { throw "PHP executable not found: $path" }
    }
    return [pscustomobject]@{
        PhpCgiPath = $cgi; PhpPath = $cli
        ActivityTimeout = $(if ($apps[0].PSObject.Properties['activityTimeout']) { [int]$apps[0].activityTimeout })
        RequestTimeout = $(if ($apps[0].PSObject.Properties['requestTimeout']) { [int]$apps[0].requestTimeout })
    }
}

function ConvertFrom-NetariumIisBinding {
    param($Binding)
    $protocol = ([string]$Binding.protocol).ToLowerInvariant()
    if ($protocol -notin @('http', 'https')) { return }
    if ([string]$Binding.bindingInformation -notmatch '\A(\*|\[[a-fA-F0-9:.%]+\]|[^:]+):([0-9]{1,5}):([^:]*)\z') {
        throw 'Unsupported HTTP(S) IIS binding format.'
    }
    $ip = $Matches[1].Trim('[', ']'); $port = [int]$Matches[2]; $hostName = $Matches[3].ToLowerInvariant()
    $address = $null
    if ($port -lt 1 -or $port -gt 65535 -or ($ip -ne '*' -and -not [Net.IPAddress]::TryParse($ip, [ref]$address))) {
        throw 'Unsupported HTTP(S) IIS binding address or port.'
    }
    return [pscustomobject]@{ Protocol = $protocol; Address = $address; Port = $port; HostName = $hostName }
}

function Test-NetariumBindingAddress {
    param($Binding, [Net.IPAddress]$Address)
    if ($null -eq $Binding.Address) { return $true }
    if ($Binding.Address.Equals($Address)) { return $true }
    return ($Binding.Address.Equals([Net.IPAddress]::Any) -or $Binding.Address.Equals([Net.IPAddress]::IPv6Any)) -and
        $Binding.Address.AddressFamily -eq $Address.AddressFamily
}

function Get-NetariumLocalVerificationAddresses {
    param([uri]$Url)
    $name = $Url.DnsSafeHost.Trim('[', ']')
    $ip = $null
    if ([Net.IPAddress]::TryParse($name, [ref]$ip)) {
        $addresses = @($ip)
    } else {
        try { $addresses = @([Net.Dns]::GetHostAddresses($name)) }
        catch { throw "Cannot resolve IIS verification host '$name'. Check local DNS or specify a verified endpoint." }
    }
    $local = @([Net.NetworkInformation.NetworkInterface]::GetAllNetworkInterfaces() |
        Where-Object { $_.OperationalStatus -eq 'Up' } |
        ForEach-Object { $_.GetIPProperties().UnicastAddresses } |
        ForEach-Object { $_.Address })
    if (-not $addresses.Count -or @($addresses | Where-Object { -not [Net.IPAddress]::IsLoopback($_) -and $_ -notin $local }).Count) {
        throw "IIS verification host '$name' must resolve only to local addresses. Check DNS/proxy configuration."
    }
    $proxy = [Net.WebRequest]::DefaultWebProxy
    if ($proxy -and -not $proxy.IsBypassed($Url)) { throw 'IIS verification URL uses a proxy. Configure direct access before automatic verification.' }
    return $addresses
}

function ConvertTo-NetariumVerificationUri {
    param([string]$Url)
    $uri = $null
    if (-not [Uri]::TryCreate($Url, [UriKind]::Absolute, [ref]$uri) -or $uri.Scheme -notin @('http', 'https') -or
        $uri.UserInfo -or $uri.Query -or $uri.Fragment -or $uri.AbsolutePath -ne '/') {
        throw 'Verification URL must be an absolute HTTP(S) site-root URL without credentials, query or fragment.'
    }
    return $uri
}

function Resolve-NetariumDeploymentUrls {
    param($TargetSite, [object[]]$Sites, [string]$VerificationUrl, [string[]]$MaintenanceVerificationUrl)

    $targetBindings = @(foreach ($binding in $TargetSite.Bindings.Collection) {
        $parsed = ConvertFrom-NetariumIisBinding $binding
        if (-not $parsed) { throw 'Unsupported site binding; every binding must be verifiable for maintenance.' }
        if ($parsed.HostName -match '[*?]') { throw 'Cannot verify all requests to a wildcard IIS host name.' }
        $parsed
    })
    if (-not $targetBindings.Count) { throw 'The IIS site has no HTTP(S) binding.' }
    $otherBindings = @(foreach ($site in $Sites) {
        if ($site.Name -ine $TargetSite.Name) {
            foreach ($binding in $site.Bindings.Collection) { ConvertFrom-NetariumIisBinding $binding }
        }
    })
    $urls = @($MaintenanceVerificationUrl | Where-Object { $_ })
    if (-not $urls.Count) {
        $urls = @(foreach ($binding in $targetBindings) {
            $name = $binding.HostName
            if (-not $name) {
                $name = if ($null -eq $binding.Address -or $binding.Address.Equals([Net.IPAddress]::Any)) { '127.0.0.1' }
                    elseif ($binding.Address.Equals([Net.IPAddress]::IPv6Any)) { '::1' }
                    else { $binding.Address.ToString() }
            }
            if ($name.Contains(':')) { $name = "[$name]" }
            $defaultPort = if ($binding.Protocol -eq 'https') { 443 } else { 80 }
            $portPart = if ($binding.Port -ne $defaultPort) { ":$($binding.Port)" } else { '' }
            "$($binding.Protocol)://${name}${portPart}/"
        })
    }
    $representative = $VerificationUrl
    if (-not $representative) {
        $https = @($urls | Where-Object { $_ -like 'https://*' })
        $representative = if ($https.Count) { $https[0] } else { $urls[0] }
    }
    $covered = @{}
    foreach ($url in @(($urls + @($representative)) | Select-Object -Unique)) {
        $uri = ConvertTo-NetariumVerificationUri $url
        $name = $uri.DnsSafeHost.Trim('[', ']')
        $hostIp = $null
        if ([Net.IPAddress]::TryParse($name, [ref]$hostIp)) { $name = $hostIp.ToString() }
        $addresses = @(Get-NetariumLocalVerificationAddresses $uri)
        $matched = -1
        foreach ($address in $addresses) {
            $routes = @(for ($i = 0; $i -lt $targetBindings.Count; $i++) {
                $binding = $targetBindings[$i]
                if ($binding.Protocol -eq $uri.Scheme -and $binding.Port -eq $uri.Port -and
                    ($binding.HostName -eq $name -or -not $binding.HostName) -and (Test-NetariumBindingAddress $binding $address)) { $i }
            })
            $named = @($routes | Where-Object { $targetBindings[$_].HostName })
            if ($named.Count) { $routes = $named }
            if ($routes.Count -ne 1 -or ($matched -ge 0 -and $matched -ne $routes[0])) {
                throw "Verification URL does not identify a unique binding on the target site: $($uri.AbsoluteUri)"
            }
            $matched = $routes[0]
            $target = $targetBindings[$matched]
            $explicitBoundIp = $null -ne $target.Address -and
                -not $target.Address.Equals([Net.IPAddress]::Any) -and
                -not $target.Address.Equals([Net.IPAddress]::IPv6Any)
            if (-not $target.HostName -and -not $uri.IsLoopback -and (-not $explicitBoundIp -or $name -ne $target.Address.ToString())) {
                throw 'A hostless binding requires a loopback URL or its explicit bound IP address.'
            }
            foreach ($other in $otherBindings) {
                if ($other.Protocol -eq $uri.Scheme -and $other.Port -eq $uri.Port -and
                    (Test-NetariumBindingAddress $other $address) -and
                    ($other.HostName -eq $name -or ($other.HostName -and $name -like $other.HostName) -or (-not $other.HostName -and -not $target.HostName))) {
                    throw "Verification URL overlaps another IIS site's binding: $($uri.AbsoluteUri)"
                }
            }
        }
        if ($url -in $urls) { $covered[$matched] = $true }
    }
    if ($covered.Count -ne $targetBindings.Count) { throw 'Supply maintenance verification URLs for every IIS binding.' }
    Assert-NetariumMaintenanceBindingCoverage -Bindings @($TargetSite.Bindings.Collection) -VerificationUrl $urls
    return [pscustomobject]@{ VerificationUrl = $representative; MaintenanceVerificationUrl = $urls }
}

function Get-NetariumDeploymentContext {
    param([string]$SiteName, [string]$InstallRoot, [string]$ApplicationPoolName, [string]$PhpCgiPath,
        [string]$VerificationUrl, [string[]]$MaintenanceVerificationUrl, [switch]$NonInteractive)

    $sites = @(Get-Website -ErrorAction Stop)
    $selected = Select-NetariumDeploymentSite -Sites $sites -SiteName $SiteName -InstallRoot $InstallRoot -NonInteractive:$NonInteractive
    if (-not $selected) { return }
    $site = $selected.Site
    $name = [string]$site.Name; $pool = [string]$site.ApplicationPool
    if ($name -notmatch '\A[A-Za-z0-9._ -]{1,64}\z' -or $pool -notmatch '\A[A-Za-z0-9._ -]{1,64}\z') {
        throw 'Unsupported site or application pool name.'
    }
    if ($ApplicationPoolName -and $ApplicationPoolName -ine $pool) { throw '-ApplicationPoolName does not match the root IIS site assignment.' }
    Assert-NetariumMaintenanceRecoveryTarget -InstallRoot $selected.InstallRoot -Maintenance @{ SiteName = $name; ApplicationPoolName = $pool }
    Assert-NetariumAppPoolIdentityIsolation -ApplicationPoolName $pool
    $php = Get-NetariumDeploymentPhp -SiteName $name -PhpCgiPath $PhpCgiPath
    $target = Get-NetariumDeploymentIisState $site $sites $selected.InstallRoot $VerificationUrl $MaintenanceVerificationUrl
    $target | Add-Member -NotePropertyMembers @{ PhpCgiPath = $php.PhpCgiPath; PhpPath = $php.PhpPath }
    return $target
}

function Get-NetariumExplicitDeploymentTarget {
    param([string]$SiteName, [string]$InstallRoot, [string]$ApplicationPoolName,
        [string]$VerificationUrl, [string[]]$MaintenanceVerificationUrl)

    Assert-WebAdministration
    $sites = @(Get-Website -ErrorAction Stop)
    $target = @($sites | Where-Object { $_.Name -ieq $SiteName })
    if (-not $target.Count) {
        throw "IIS site '$SiteName' was not found. Check -SiteName and the assigned application pool (-ApplicationPoolName '$ApplicationPoolName')."
    }
    Assert-NetariumAppPoolIdentityIsolation -ApplicationPoolName $ApplicationPoolName
    Assert-NetariumMaintenanceRecoveryTarget -InstallRoot $InstallRoot -Maintenance @{
        SiteName = $SiteName; ApplicationPoolName = $ApplicationPoolName
    }
    if ($target.Count -ne 1 -or $target[0].ApplicationPool -ine $ApplicationPoolName -or
        (ConvertTo-NetariumAbsolutePath ([Environment]::ExpandEnvironmentVariables([string]$target[0].PhysicalPath))) -ine (Join-Path $InstallRoot 'public')) {
        throw 'Site/pool/install root mismatch.'
    }
    return Get-NetariumDeploymentIisState $target[0] $sites $InstallRoot $VerificationUrl $MaintenanceVerificationUrl
}

function Get-NetariumDeploymentIisState {
    param($Site, [object[]]$Sites, [string]$InstallRoot, [string]$VerificationUrl, [string[]]$MaintenanceVerificationUrl)
    foreach ($other in $Sites) {
        if ($other.Name -ieq $Site.Name) { continue }
        $otherPublic = [Environment]::ExpandEnvironmentVariables([string]$other.PhysicalPath)
        if ($otherPublic -match '\A(?:[A-Za-z]:[\\/]|\\\\)' -and (Test-NetariumPathOverlap $otherPublic $InstallRoot)) {
            throw 'Another IIS site overlaps the Netarium installation.'
        }
    }
    $siteState = [string](Get-WebSiteState -Name $Site.Name -ErrorAction Stop).Value
    $poolState = [string](Get-WebAppPoolState -Name $Site.ApplicationPool -ErrorAction Stop).Value
    if ($siteState -notin @('Started', 'Stopped') -or $poolState -notin @('Started', 'Stopped')) { throw 'IIS is transitioning.' }
    $running = $siteState -eq 'Started' -and $poolState -eq 'Started'
    $urls = if ($running) { Resolve-NetariumDeploymentUrls $Site $Sites $VerificationUrl $MaintenanceVerificationUrl }
    return [pscustomobject]@{
        SiteName = $Site.Name; SiteId = [string]$Site.Id; InstallRoot = $InstallRoot; ApplicationPoolName = $Site.ApplicationPool
        Running = $running; SiteState = $siteState; PoolState = $poolState
        Bindings = @($Site.Bindings.Collection | ForEach-Object { '{0}/{1}' -f $_.protocol, $_.bindingInformation } | Sort-Object)
        VerificationUrl = if ($urls) { $urls.VerificationUrl } else { '' }
        MaintenanceVerificationUrl = if ($urls) { $urls.MaintenanceVerificationUrl } else { @() }
    }
}

function Assert-NetariumDeploymentTargetUnchanged {
    param($Target, $Current)
    if ($Current.SiteId -ne $Target.SiteId -or $Current.SiteState -ne $Target.SiteState -or
        $Current.PoolState -ne $Target.PoolState -or ($Current.Bindings -join "`n") -cne ($Target.Bindings -join "`n")) {
        throw 'The IIS site, running state or bindings changed after discovery; rerun the operation.'
    }
}

function Write-FullMaintenancePlan {
    param($Target, [string[]]$VerificationUrl)
    if ($Target.Running) {
        Write-Host "Maintenance verification: $($VerificationUrl -join ', ')"
    } else {
        Write-Host 'HTTP verification is skipped because the site or pool is stopped. It will not be started for verification.'
    }
    Write-NetariumIisStopScope $Target.SiteState $Target.PoolState
}

function Assert-NetariumVerificationConnection {
    param([string[]]$Urls)
    foreach ($url in $Urls) {
        # Test transport without running PHP, following redirects or bypassing certificate validation.
        $request = [Net.HttpWebRequest]::Create([uri]::new([uri]$url, 'web.config'))
        $request.Method = 'HEAD'; $request.AllowAutoRedirect = $false; $request.Timeout = 3000; $request.ReadWriteTimeout = 3000
        try { $response = $request.GetResponse(); $response.Dispose() }
        catch [Net.WebException] {
            if ($null -eq $_.Exception.Response) { throw "Cannot reach IIS verification URL '$url': $($_.Exception.Status). Check DNS, port and TLS certificate." }
            $_.Exception.Response.Dispose()
        }
    }
}
