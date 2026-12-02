$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
. (Join-Path $root 'scripts/deployment-common.ps1')
. (Join-Path $root 'scripts/deployment-context.ps1')

function Assert-Fails($Action, $Message) {
    try { & $Action | Out-Null }
    catch { if ($_.Exception.Message -like $Message) { return }; throw }
    throw "Expected failure: $Message"
}
function New-Binding($Protocol, $Info) { [pscustomobject]@{ protocol = $Protocol; bindingInformation = $Info } }
function New-Site($Name, $PhysicalPath, $Pool, $Bindings) {
    [pscustomobject]@{ Name = $Name; Id = 1; PhysicalPath = $PhysicalPath; ApplicationPool = $Pool; Bindings = @{ Collection = @($Bindings) } }
}

$scratch = Join-Path ([IO.Path]::GetTempPath()) ('netarium-context-' + [guid]::NewGuid().ToString('N'))
$env:NETARIUM_CONTEXT_TEST_ROOT = $scratch
try {
    foreach ($name in @('inventory', 'second', 'unrelated')) {
        $install = Join-Path $scratch $name
        New-Item -ItemType Directory -Path (Join-Path $install 'public'), (Join-Path $install 'config') -Force | Out-Null
        [IO.File]::WriteAllText((Join-Path $install 'bootstrap.php'), '<?php \Netarium\Autoloader::register();')
        [IO.File]::WriteAllText((Join-Path $install 'config/app.php'), '<?php throw new Exception("must never execute");')
        [IO.File]::WriteAllText((Join-Path $install 'public/api.php'), '')
        if ($name -ne 'unrelated') { [IO.File]::WriteAllText((Join-Path $install 'public/web.config'), '') }
    }
    $site = New-Site 'Inventory HQ' '%NETARIUM_CONTEXT_TEST_ROOT%\inventory\.\public\' 'Custom pool' @(
        (New-Binding 'http' '*:80:'), (New-Binding 'https' '*:443:inventory.example.test'), (New-Binding 'http' '[::1]:8081:')
    )
    $second = New-Site 'Second' (Join-Path $scratch 'second/public') 'Other pool' @()
    $unrelated = New-Site 'Netarium' (Join-Path $scratch 'unrelated/public') 'Unrelated' @()
    $selected = Select-NetariumDeploymentSite @($unrelated, $site) -NonInteractive
    if ($selected.Site.Name -ne 'Inventory HQ' -or $selected.InstallRoot -ne (Join-Path $scratch 'inventory')) { throw 'Wrong discovery target.' }
    Assert-Fails { Select-NetariumDeploymentSite @($unrelated) -NonInteractive } '*No Netarium installation*'
    Assert-Fails { Select-NetariumDeploymentSite @($site, $second) -NonInteractive } '*Multiple Netarium installations*'
    Assert-Fails { Select-NetariumDeploymentSite @($site, $second) -SiteName 'Second' -InstallRoot (Join-Path $scratch 'inventory') } '*No Netarium installation*'
    & {
        function Assert-NetariumNoReparsePoint([string]$Path) {
            if ((Split-Path -Leaf $Path) -eq $failedMarker) { throw 'Access denied for test marker.' }
        }
        foreach ($failedMarker in @('bootstrap.php', 'app.php', 'web.config', 'api.php')) {
            Assert-Fails { Select-NetariumDeploymentSite @($site) -NonInteractive } `
                "Cannot check '*$failedMarker' for IIS site 'Inventory HQ' during discovery: Access denied for test marker. Specify -SiteName or -InstallRoot*"
        }
    }
    $script:answers = [Collections.Generic.Queue[string]]::new()
    function Read-Host($Prompt) { $script:answers.Dequeue() }
    $answers.Enqueue('99'); $answers.Enqueue('2')
    if ((Select-NetariumDeploymentSite @($site, $second)).Site.Name -ne 'Second') { throw 'Wrong numbered selection.' }
    $answers.Enqueue('0')
    if (Select-NetariumDeploymentSite @($site, $second)) { throw 'Cancelled selection returned a target.' }

    $phpDir = Join-Path $scratch 'php'
    New-Item -ItemType Directory -Path $phpDir | Out-Null
    $cgi = Join-Path $phpDir 'php-cgi.exe'
    $cli = Join-Path $phpDir 'php.exe'
    [IO.File]::WriteAllText($cgi, ''); [IO.File]::WriteAllText($cli, '')
    $script:handlers = @([pscustomobject]@{ path = '*.php'; modules = 'FastCgiModule'; scriptProcessor = $cgi })
    $script:apps = @([pscustomobject]@{ fullPath = $cgi; arguments = '' })
    function Get-NetariumWebCollection($PSPath, $Filter) {
        if ($Filter -like '*handlers*') { return $script:handlers }
        return $script:apps
    }
    if ((Get-NetariumDeploymentPhp $site.Name).PhpPath -ne $cli) { throw 'Did not select sibling CLI.' }
    Assert-Fails { Get-NetariumDeploymentPhp $site.Name (Join-Path $scratch 'other/php-cgi.exe') } '*does not match*'
    $handlers[0].scriptProcessor = "$cgi|-d expose_php=0"
    Assert-Fails { Get-NetariumDeploymentPhp $site.Name } '*without arguments*'
    $handlers[0].scriptProcessor = $cgi
    $handlers += [pscustomobject]@{ path = '*.php'; modules = 'FastCgiModule'; scriptProcessor = 'C:\other\php-cgi.exe' }
    Assert-Fails { Get-NetariumDeploymentPhp $site.Name } '*one effective PHP*'
    $handlers = @($handlers[0]); $apps[0].arguments = '-n'
    Assert-Fails { Get-NetariumDeploymentPhp $site.Name } '*No unique FastCGI application*'
    $apps[0].arguments = ''

    function Get-Website($Name) { if ($Name) { return $site }; return @($site, $second) }
    function Get-WebApplication($Site) { }
    function Get-WebSiteState($Name) { @{ Value = 'Stopped' } }
    function Get-WebAppPoolState($Name) { @{ Value = 'Started' } }
    function Assert-NetariumAppPoolIdentityIsolation($ApplicationPoolName) { }
    Assert-Fails { Get-NetariumDeploymentContext -SiteName $site.Name -ApplicationPoolName 'wrong' } '*does not match*'
    $second.ApplicationPool = $site.ApplicationPool
    Assert-Fails { Get-NetariumDeploymentContext -SiteName $site.Name } '*pool is shared*'
    $second.ApplicationPool = 'Other pool'
    $ctx = Get-NetariumDeploymentContext -SiteName $site.Name
    if ($ctx.Running -or $ctx.VerificationUrl -or $ctx.MaintenanceVerificationUrl) { throw 'Stopped target must not require HTTP verification.' }
    $second.PhysicalPath = Join-Path $scratch 'inventory/public'
    Assert-Fails { Get-NetariumDeploymentContext -SiteName $site.Name } '*Another IIS site overlaps*'
    Assert-Fails { Get-NetariumExplicitDeploymentTarget $site.Name $ctx.InstallRoot $site.ApplicationPool } '*Another IIS site overlaps*'
    $second.PhysicalPath = Join-Path $scratch 'second/public'
    $originalPhysicalPath = $site.PhysicalPath
    $literalRoot = Join-Path $scratch '%NetariumLiteralFolder%'
    $site.PhysicalPath = Join-Path $literalRoot 'public'
    $explicit = Get-NetariumExplicitDeploymentTarget $site.Name $literalRoot $site.ApplicationPool
    if ($explicit.InstallRoot -ne $literalRoot) { throw 'Explicit target did not preserve the literal directory name.' }
    $site.PhysicalPath = $originalPhysicalPath

    function Get-NetariumLocalVerificationAddresses([uri]$Url) {
        if ($Url.Host -eq 'inventory.example.test') { return [Net.IPAddress]::Loopback }
        if ($Url.Host -eq 'unresolved.example.test') { throw 'Cannot resolve IIS verification host.' }
        return [Net.IPAddress]::Parse($Url.DnsSafeHost.Trim('[', ']'))
    }
    $urls = Resolve-NetariumDeploymentUrls $site @($site, $second)
    if ($urls.VerificationUrl -ne 'https://inventory.example.test/' -or $urls.MaintenanceVerificationUrl.Count -ne 3 -or
        'http://127.0.0.1/' -notin $urls.MaintenanceVerificationUrl -or 'http://[::1]:8081/' -notin $urls.MaintenanceVerificationUrl) {
        throw 'Incorrect representative URL or maintenance coverage.'
    }
    Assert-Fails { Resolve-NetariumDeploymentUrls $site @($site) -MaintenanceVerificationUrl @('http://127.0.0.1/') } '*every IIS binding*'
    Assert-Fails { Resolve-NetariumDeploymentUrls $site @($site) -VerificationUrl 'http://127.0.0.1:8000/' } '*unique binding*'
    Assert-Fails { Resolve-NetariumDeploymentUrls $site @($site) -VerificationUrl 'http://192.0.2.10/' } '*loopback URL or its explicit bound IP*'
    $credBuilder = [UriBuilder]::new('https', 'inventory.example.test')
    $credBuilder.UserName = 'user'
    $credBuilder.Password = 'dummy'
    Assert-Fails { Resolve-NetariumDeploymentUrls $site @($site) -VerificationUrl $credBuilder.Uri.AbsoluteUri } '*without credentials*'
    $explicitIpSite = New-Site 'Explicit IP' (Join-Path $scratch 'inventory/public') 'Custom pool' @(
        (New-Binding 'http' '192.0.2.10:8082:')
    )
    $explicitUrls = Resolve-NetariumDeploymentUrls $explicitIpSite @($explicitIpSite)
    if ($explicitUrls.VerificationUrl -ne 'http://192.0.2.10:8082/') { throw 'Did not accept explicit bound IP binding.' }
    $second.Bindings.Collection = @((New-Binding 'http' '127.0.0.1:80:'))
    Assert-Fails { Resolve-NetariumDeploymentUrls $site @($site, $second) } '*overlaps another IIS site*'
    $site.Bindings.Collection += (New-Binding 'net.tcp' '808:*')
    Assert-Fails { Resolve-NetariumDeploymentUrls $site @($site) } '*every binding*'
    $site.Bindings.Collection = @((New-Binding 'https' '*:443:unresolved.example.test'))
    Assert-Fails { Resolve-NetariumDeploymentUrls $site @($site) } '*Cannot resolve*'
    Write-Host 'PASS: IIS discovery, PHP pairing, stopped site and verification URL boundaries.'
} finally {
    Remove-Item Env:NETARIUM_CONTEXT_TEST_ROOT -ErrorAction SilentlyContinue
    if (Test-Path -LiteralPath $scratch) { Remove-Item -LiteralPath $scratch -Recurse -Force }
}
