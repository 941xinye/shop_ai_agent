# 一键启动/停止电商助手后台服务（飞书长连接 + 队列 worker）
#
# 用法：
#   powershell -ExecutionPolicy Bypass -File scripts\start-feishu.ps1          启动
#   powershell -ExecutionPolicy Bypass -File scripts\start-feishu.ps1 stop     停止
#   powershell -ExecutionPolicy Bypass -File scripts\start-feishu.ps1 status   查看状态
#   powershell -ExecutionPolicy Bypass -File scripts\start-feishu.ps1 watch    保活队列与调度器

param(
    [ValidateSet('start', 'stop', 'status', 'watch')]
    [string]$Action = 'start',
    [ValidateRange(0, 10080)]
    [int]$WatchMinutes = 0
)

$ErrorActionPreference = 'Stop'

$root = Split-Path -Parent $PSScriptRoot
$logDir = Join-Path $root 'storage\logs'
$watchName = 'Local\ShopWatch-' + ($root.ToLowerInvariant() -replace '[\\:]', '_')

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
        Command = 'artisan queue:work database --queue=default --timeout=180'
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

$artisan = Join-Path $root 'artisan'
$queueFile = Join-Path $logDir 'feishu-team-queue.txt'
$lastQueue = 'team'
if (Test-Path -LiteralPath $queueFile -PathType Leaf) {
    $savedQueue = ([string](Get-Content -LiteralPath $queueFile -Raw)).Trim()
    if ($savedQueue -match '^[a-zA-Z0-9_-]+$') { $lastQueue = $savedQueue }
}
# Stopping must work even when Laravel cannot boot or the queue was renamed.
if ($Action -eq 'stop') {
    $runtime = [pscustomobject]@{ queue = $lastQueue }
} else {
    $runtime = & php $artisan team:check --runtime
    if ($LASTEXITCODE -ne 0) { throw '无法读取 Laravel 队列配置' }
    $runtime = $runtime | ConvertFrom-Json
}
$services += [pscustomobject]@{
    Name = '内容任务 worker'
    Pattern = "artisan queue:work database --queue=$($runtime.queue)"
    Command = "artisan queue:work database --queue=$($runtime.queue) --timeout=180 --sleep=1"
    Out = 'team-worker.out.log'
    Err = 'team-worker.err.log'
}
$services += [pscustomobject]@{
    Name = 'Laravel 调度器'
    Pattern = 'artisan schedule:work'
    Command = 'artisan schedule:work'
    Out = 'scheduler.out.log'
    Err = 'scheduler.err.log'
}

$router = Join-Path $PSScriptRoot 'p01-router.php'
$tls = Join-Path $PSScriptRoot 'p01-tls.cjs'

function Find-FixtureProcess([string]$Name, [string]$ScriptPath) {
    Get-CimInstance Win32_Process -Filter "Name='$Name'" |
        Where-Object { $_.CommandLine -and (Test-ProjectCommand $_.CommandLine $ScriptPath) }
}

function Start-Fixture([string]$PhpExe) {
    $dir = $runtime.dir
    foreach ($file in 'wordpress/wp-load.php','db.sqlite','cert.pem','key.pem') {
        if (!(Test-Path -LiteralPath (Join-Path $dir $file) -PathType Leaf)) {
            throw "本机验收站缺少 $file，请检查 TEAM_P01_DIR"
        }
    }
    if (!(Find-FixtureProcess 'php.exe' $router)) {
        $web = Start-Process -FilePath $PhpExe -WorkingDirectory $dir -WindowStyle Hidden -PassThru `
            -ArgumentList "-d memory_limit=512M -S 127.0.0.1:19942 -t wordpress `"$router`"" `
            -RedirectStandardError (Join-Path $logDir 'p01-web.log')
        Start-Sleep -Seconds 1
        if ($web.HasExited) { throw '本机站启动失败，请检查端口 19942 和 p01-web.log' }
    }
    if (!(Find-FixtureProcess 'node.exe' $tls)) {
        $nodeExe = & node -p 'process.execPath'
        $proxy = Start-Process -FilePath $nodeExe -WorkingDirectory $dir -WindowStyle Hidden -PassThru `
            -ArgumentList "`"$tls`"" -RedirectStandardError (Join-Path $logDir 'p01-tls.log')
        Start-Sleep -Seconds 1
        if ($proxy.HasExited) { throw '本机 HTTPS 启动失败，请检查端口 19943 和 p01-tls.log' }
    }
}

function Test-ProjectCommand([string]$CommandLine, [string]$ScriptPath, [string]$Arguments = '') {
    $pathPattern = [regex]::Escape($ScriptPath.Replace('/', '\'))
    $pattern = '(?:^|\s)(?:"' + $pathPattern + '"|' + $pathPattern + ')'
    if ($Arguments) {
        $pattern += '\s+' + [regex]::Escape($Arguments)
    }
    return $CommandLine.Replace('/', '\') -match ($pattern + '(?:\s|$)')
}

function Find-PhpProcesses([string]$Pattern) {
    Get-CimInstance Win32_Process -Filter "Name='php.exe'" |
        Where-Object {
            $_.CommandLine -and (Test-ProjectCommand $_.CommandLine $artisan ($Pattern -replace '^artisan ', ''))
        }
}

function Test-RunningServices {
    $cache = Get-Item -LiteralPath (Join-Path $root 'bootstrap\cache\config.php') -ErrorAction SilentlyContinue
    $lastChange = '.env','config\services.php','config\team.php' | ForEach-Object { Get-Item -LiteralPath (Join-Path $root $_) -Force -ErrorAction SilentlyContinue } |
        Sort-Object LastWriteTime -Descending | Select-Object -First 1
    if ($cache) {
        if ($cache.LastWriteTime -lt $lastChange.LastWriteTime) { throw '配置缓存过期，请执行 php artisan config:clear 后重启' }
        $lastChange = $cache
    }
    foreach ($s in $services) {
        $processes = @(Find-PhpProcesses $s.Pattern)
        if (!$processes.Count) { throw "$($s.Name) 未运行，请查看 $($s.Err)" }
        if ($s.Command -eq 'artisan schedule:work') {
            if ($processes.Count -gt 1) { throw '检测到多个调度器，请检查启动方式' }
            continue
        }
        foreach ($process in $processes) {
            if ($process.CreationDate -lt $lastChange.LastWriteTime) {
                throw "$($s.Name) 启动后配置发生变化，请在任务空闲时执行 stop 再 start"
            }
        }
    }
    if (!(Find-PhpProcesses 'artisan feishu:websocket-worker')) { throw '飞书事件处理进程未运行' }
    & php $artisan team:check
    if ($LASTEXITCODE -ne 0) { throw '内容服务自检未通过，请按提示排查后重新启动' }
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
    $signal = $null
    if ([Threading.EventWaitHandle]::TryOpenExisting($watchName, [ref]$signal)) {
        [void]$signal.Set()
        $signal.Dispose()
        $deadline = (Get-Date).AddSeconds(30)
        while ([Threading.EventWaitHandle]::TryOpenExisting($watchName, [ref]$signal)) {
            $signal.Dispose()
            if ((Get-Date) -ge $deadline) { throw '保活进程未退出，请稍后重试' }
            Start-Sleep -Milliseconds 200
        }
    }
    foreach ($p in @((Find-FixtureProcess 'php.exe' $router); (Find-FixtureProcess 'node.exe' $tls))) {
        if ($p) { Stop-Process -Id $p.ProcessId -Force -ErrorAction SilentlyContinue }
    }
    foreach ($pattern in @($services.Pattern) + @('artisan feishu:websocket-worker')) {
        foreach ($p in @(Find-PhpProcesses $pattern)) {
            Stop-Process -Id $p.ProcessId -Force -ErrorAction SilentlyContinue
        }
    }

    $sidecar = Join-Path $root 'resources\js\feishu-websocket.mjs'
    Get-CimInstance Win32_Process -Filter "Name='node.exe'" |
        Where-Object { $_.CommandLine -and (Test-ProjectCommand $_.CommandLine $sidecar) } |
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

    if ($lastQueue -cne $runtime.queue -and (Find-PhpProcesses "artisan queue:work database --queue=$lastQueue")) {
        throw '内容队列名已改变，请先停止旧服务'
    }
    if ($lastQueue -cne $runtime.queue) {
        Set-Content -LiteralPath $queueFile -Value $runtime.queue -Encoding ascii
    }
    if ($runtime.dir -and $Action -ne 'watch') { Start-Fixture $phpExe }
    foreach ($s in $services) {
        $running = @(Find-PhpProcesses $s.Pattern)

        if ($running.Count -gt 0) {
            if ($Action -eq 'watch') { continue }
            Write-Host ("[跳过] {0} 已在运行，PID: {1}" -f $s.Name, ($running.ProcessId -join ', ')) -ForegroundColor Cyan
            continue
        }

        $command = $s.Command.Replace('artisan ', ('"{0}" ' -f $artisan))
        $argLine = if ($phpIni -ne '') { "-c `"$phpIni`" $command" } else { $command }

        $process = Start-Process -FilePath $phpExe -ArgumentList $argLine -WorkingDirectory $root `
            -WindowStyle Hidden -PassThru `
            -RedirectStandardOutput (Join-Path $logDir $s.Out) `
            -RedirectStandardError (Join-Path $logDir $s.Err)

        Write-Host ("[启动] {0}  PID: {1}" -f $s.Name, $process.Id) -ForegroundColor Green
    }

    if ($Action -eq 'watch') { return }
    Start-Sleep -Seconds 5

    Test-RunningServices

    Write-Host '后台服务已启动，可在飞书里发送 /help 验证。' -ForegroundColor Green
}

switch ($Action) {
    'watch' {
        $services = @($services | Where-Object { $_.Command -ne 'artisan feishu:listen' })
        $created = $false
        $signal = [Threading.EventWaitHandle]::new($false, 'ManualReset', $watchName, [ref]$created)
        if (!$created) { $signal.Dispose(); throw '当前项目已有保活进程' }
        $deadline = if ($WatchMinutes) { (Get-Date).AddMinutes($WatchMinutes) } else { [datetime]::MaxValue }
        try {
            . (Join-Path $PSScriptRoot 'queue-watch.ps1')
            Invoke-QueueWatch -Probe {
                $health = & php $artisan ops:queue-health 2>&1
                if ($LASTEXITCODE -eq 0) { return 'healthy' }
                if ("$health" -notmatch 'ready=|probe_failed:') { throw 'Health command failed' }
                return "unhealthy $health"
            } -EnsureRunning {
                if (!$signal.WaitOne(0)) { Start-Services }
            } -Wait {
                param($seconds)
                $remaining = ($deadline - (Get-Date)).TotalMilliseconds
                if ($remaining -le 0) { return $true }
                return $signal.WaitOne([int][Math]::Min($remaining, $seconds * 1000.0)) -or (Get-Date) -ge $deadline
            }
        } finally { $signal.Dispose() }
    }
    'start' { Start-Services }
    'stop' { Stop-Services }
    'status' {
        Show-Status
        Test-RunningServices
    }
}
