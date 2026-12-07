# 一键启动/停止电商助手后台服务（飞书长连接 + 队列 worker）
#
# 用法：
#   powershell -ExecutionPolicy Bypass -File scripts\start-feishu.ps1          启动
#   powershell -ExecutionPolicy Bypass -File scripts\start-feishu.ps1 stop     停止
#   powershell -ExecutionPolicy Bypass -File scripts\start-feishu.ps1 status   查看状态

param(
    [ValidateSet('start', 'stop', 'status')]
    [string]$Action = 'start'
)

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot
$logDir = Join-Path $root 'storage\logs'

$services = @(
    [pscustomobject]@{
        Name    = '飞书长连接监听'
        Pattern = 'artisan feishu:listen'
        Command = 'artisan feishu:listen'
        Out     = 'feishu-listen.out.log'
        Err     = 'feishu-listen.err.log'
    },
    [pscustomobject]@{
        Name    = '默认队列 worker'
        Pattern = 'artisan queue:work database --queue=default'
        Command = 'artisan queue:work database --queue=default'
        Out     = 'queue-worker.out.log'
        Err     = 'queue-worker.err.log'
    },
    [pscustomobject]@{
        Name    = '环境搭建长队列 worker'
        Pattern = 'artisan queue:work environment --queue=environment-setup'
        Command = 'artisan queue:work environment --queue=environment-setup --timeout=7200'
        Out     = 'environment-worker.out.log'
        Err     = 'environment-worker.err.log'
    },
    [pscustomobject]@{
        Name    = '仿站长队列 worker'
        Pattern = 'artisan queue:work site_clone --queue=site-clone'
        Command = 'artisan queue:work site_clone --queue=site-clone --timeout=3600'
        Out     = 'site-clone-worker.out.log'
        Err     = 'site-clone-worker.err.log'
    }
)

function Find-PhpProcesses([string]$Pattern) {
    Get-CimInstance Win32_Process -Filter "Name='php.exe'" |
        Where-Object { $_.CommandLine -and $_.CommandLine -match $Pattern }
}

function Show-Status {
    foreach ($s in $services) {
        $procs = @(Find-PhpProcesses $s.Pattern)

        if ($procs.Count -gt 0) {
            Write-Host ("[运行中] {0}  PID: {1}" -f $s.Name, ($procs.ProcessId -join ', ')) -ForegroundColor Green
        }
        else {
            Write-Host ("[已停止] {0}" -f $s.Name) -ForegroundColor Yellow
        }
    }
}

function Stop-Services {
    foreach ($pattern in @('artisan feishu:listen', 'feishu:websocket-worker', 'queue:work')) {
        foreach ($p in @(Find-PhpProcesses $pattern)) {
            Stop-Process -Id $p.ProcessId -Force -ErrorAction SilentlyContinue
        }
    }

    Get-CimInstance Win32_Process -Filter "Name='node.exe'" |
        Where-Object { $_.CommandLine -and $_.CommandLine -match 'feishu-websocket\.mjs' } |
        ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }

    Write-Host '已停止飞书监听和队列 worker。' -ForegroundColor Yellow
}

function Start-Services {
    $php = (Get-Command php -ErrorAction SilentlyContinue).Source

    if (-not $php) {
        throw '未找到 php 命令，请先安装 PHP 并加入 PATH。'
    }

    # php 可能是 .cmd 包装器，这里解析出真实的 php.exe 与 php.ini，避免直接启动 .cmd 导致 PID 指向错误
    $info = @(& $php -r "echo PHP_BINARY, PHP_EOL, php_ini_loaded_file();" | Where-Object { $_ })
    $phpExe = $info[0]
    $phpIni = if ($info.Count -gt 1) { $info[1] } else { '' }

    if (-not (Test-Path $logDir)) {
        New-Item -ItemType Directory -Path $logDir -Force | Out-Null
    }

    foreach ($s in $services) {
        $running = @(Find-PhpProcesses $s.Pattern)

        if ($running.Count -gt 0) {
            Write-Host ("[跳过] {0} 已在运行，PID: {1}" -f $s.Name, ($running.ProcessId -join ', ')) -ForegroundColor Cyan
            continue
        }

        $argLine = if ($phpIni -ne '') { "-c `"$phpIni`" $($s.Command)" } else { $s.Command }

        $process = Start-Process -FilePath $phpExe -ArgumentList $argLine -WorkingDirectory $root `
            -WindowStyle Hidden -PassThru `
            -RedirectStandardOutput (Join-Path $logDir $s.Out) `
            -RedirectStandardError (Join-Path $logDir $s.Err)

        Write-Host ("[启动] {0}  PID: {1}" -f $s.Name, $process.Id) -ForegroundColor Green
    }

    Start-Sleep -Seconds 5

    if (@(Find-PhpProcesses 'artisan feishu:listen').Count -eq 0) {
        Write-Host '飞书监听启动失败，请查看 storage\logs\feishu-listen.err.log 或 agent 日志。' -ForegroundColor Red
        return
    }

    Write-Host '后台服务已启动，可在飞书里发送 /help 验证。' -ForegroundColor Green
}

switch ($Action) {
    'start' { Start-Services }
    'stop' { Stop-Services }
    'status' { Show-Status }
}
