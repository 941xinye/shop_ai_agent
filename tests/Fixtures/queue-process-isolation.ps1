# All process reads and stops are simulated. Never call native Stop-Process.
$ErrorActionPreference = 'Stop'
$project = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$stopped = New-Object 'System.Collections.Generic.List[int]'
function php { throw 'stop must work without booting Laravel' }
function Test-Path { param($LiteralPath, $PathType) return $true }
function Get-Content { param($LiteralPath, [switch]$Raw) return 'team-review' }

function Get-CimInstance {
    param($ClassName, $Filter)
    if ($Filter -eq "Name='php.exe'") {
        [pscustomobject]@{ ProcessId = 1; CommandLine = "php.exe `"$project\artisan`" feishu:websocket-worker" }
        [pscustomobject]@{ ProcessId = 2; CommandLine = "php.exe `"$project\artisan`" queue:work site_clone --queue=site-clone --timeout=3600" }
        [pscustomobject]@{ ProcessId = 3; CommandLine = "php.exe `"$project-other\artisan`" feishu:websocket-worker" }
        [pscustomobject]@{ ProcessId = 4; CommandLine = "php.exe `"$project\artisan`" queue:work site_clone --queue=site-clone-other" }
        [pscustomobject]@{ ProcessId = 5; CommandLine = 'php.exe artisan feishu:websocket-worker' }
        [pscustomobject]@{ ProcessId = 8; CommandLine = "php.exe `"$project\artisan`" queue:work database --queue=team-review --sleep=1" }
        [pscustomobject]@{ ProcessId = 9; CommandLine = "php.exe `"$project\artisan`" queue:work database --queue=team-other" }
        [pscustomobject]@{ ProcessId = 10; CommandLine = "php.exe -S 127.0.0.1:19942 `"$project\scripts\p01-router.php`"" }
    } elseif ($Filter -eq "Name='node.exe'") {
        [pscustomobject]@{ ProcessId = 6; CommandLine = "node.exe `"$project/resources/js/feishu-websocket.mjs`"" }
        [pscustomobject]@{ ProcessId = 7; CommandLine = "node.exe `"$project-other/resources/js/feishu-websocket.mjs`"" }
        [pscustomobject]@{ ProcessId = 11; CommandLine = "node.exe `"$project/scripts/p01-tls.cjs`"" }
        [pscustomobject]@{ ProcessId = 12; CommandLine = "node.exe `"$project-other/scripts/p01-tls.cjs`"" }
    } else {
        throw 'Unexpected process query'
    }
}

function Stop-Process {
    param($Id, [switch]$Force, $ErrorAction)
    $stopped.Add($Id)
}

& (Join-Path $project 'scripts\start-feishu.ps1') stop
if (($stopped | Sort-Object) -join ',' -ne '1,2,6,8,10,11') {
    throw "Unexpected matched processes: $stopped"
}
Write-Output 'Project isolation passed'
