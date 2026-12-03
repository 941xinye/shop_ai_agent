$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$Domain = {{domain}}
$DeployUser = {{username}}
$PhpZipUrl = 'https://windows.php.net/downloads/releases/archives/php-8.3.37-nts-Win32-vs16-x64.zip'

if (-not ([Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw '需要管理员权限执行环境搭建'
}

Install-WindowsFeature -Name Web-Server, Web-CGI, Web-Mgmt-Console -IncludeManagementTools
if (-not (Test-Path 'C:\PHP\php-cgi.exe')) {
    $Archive = Join-Path $env:TEMP 'shopagent-php.zip'
    Invoke-WebRequest -Uri $PhpZipUrl -OutFile $Archive -UseBasicParsing
    New-Item -ItemType Directory -Path 'C:\PHP' -Force | Out-Null
    Expand-Archive -Path $Archive -DestinationPath 'C:\PHP' -Force
    Remove-Item -LiteralPath $Archive -Force
}

Import-Module WebAdministration
$SiteRoot = "C:\Sites\$Domain"
New-Item -ItemType Directory -Path $SiteRoot -Force | Out-Null
if (-not (Test-Path (Join-Path $SiteRoot 'index.html'))) {
    Set-Content -LiteralPath (Join-Path $SiteRoot 'index.html') -Value "Environment ready for $Domain" -Encoding UTF8
}

$PhpCgi = 'C:\PHP\php-cgi.exe'
$FastCgi = 'C:\Windows\System32\inetsrv\appcmd.exe'
$FastCgiApplication = Get-WebConfiguration -PSPath 'IIS:\' -Filter "system.webServer/fastCgi/application[@fullPath='$PhpCgi']"
if (-not $FastCgiApplication) {
    & $FastCgi set config /section:system.webServer/fastCgi /+"[fullPath='$PhpCgi',maxInstances=4]" /commit:apphost
    if ($LASTEXITCODE -ne 0) {
        throw '注册 PHP FastCGI 应用失败'
    }
}
if (-not (Get-WebHandler -Name 'ShopAgent-PHP' -PSPath 'IIS:\' -ErrorAction SilentlyContinue)) {
    New-WebHandler -Name 'ShopAgent-PHP' -Path '*.php' -Verb '*' -Modules 'FastCgiModule' -ScriptProcessor $PhpCgi -ResourceType 'File' -PSPath 'IIS:\'
}
if (-not (Get-Website -Name $Domain -ErrorAction SilentlyContinue)) {
    New-Website -Name $Domain -Port 80 -HostHeader $Domain -PhysicalPath $SiteRoot | Out-Null
} else {
    Set-ItemProperty "IIS:\Sites\$Domain" -Name physicalPath -Value $SiteRoot
    Set-ItemProperty "IIS:\Sites\$Domain" -Name bindings -Value @{protocol='http';bindingInformation="*:80:$Domain"}
}

Start-Service W3SVC
Start-Website -Name $Domain

$ProbePath = Join-Path $SiteRoot 'shopagent-probe.php'
Set-Content -LiteralPath $ProbePath -Value '<?php echo "php-http-ok";' -Encoding ASCII
try {
    $Response = Invoke-WebRequest -Uri 'http://127.0.0.1/shopagent-probe.php' -Headers @{Host = $Domain} -UseBasicParsing -TimeoutSec 15
    if ($Response.StatusCode -ne 200 -or $Response.Content.Trim() -ne 'php-http-ok') {
        throw 'IIS PHP HTTP 探针校验失败'
    }
} finally {
    Remove-Item -LiteralPath $ProbePath -Force -ErrorAction SilentlyContinue
}

Write-Output "Windows IIS/PHP 环境校验完成：$Domain"
