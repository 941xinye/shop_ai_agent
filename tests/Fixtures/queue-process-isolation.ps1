# All process reads and stops are simulated. Never call native Stop-Process.
$ErrorActionPreference = 'Stop'
$project = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
$stopped = New-Object 'System.Collections.Generic.List[int]'

function Get-CimInstance {
    param($ClassName, $Filter)
    if ($Filter -eq "Name='php.exe'") {
        [pscustomobject]@{ ProcessId = 1; CommandLine = "php.exe `"$project\artisan`" feishu:websocket-worker" }
        [pscustomobject]@{ ProcessId = 2; CommandLine = "php.exe `"$project\artisan`" queue:work site_clone --queue=site-clone --timeout=3600" }
        [pscustomobject]@{ ProcessId = 3; CommandLine = "php.exe `"$project-other\artisan`" feishu:websocket-worker" }
        [pscustomobject]@{ ProcessId = 4; CommandLine = "php.exe `"$project\artisan`" queue:work site_clone --queue=site-clone-other" }
        [pscustomobject]@{ ProcessId = 5; CommandLine = 'php.exe artisan feishu:websocket-worker' }
    } elseif ($Filter -eq "Name='node.exe'") {
        [pscustomobject]@{ ProcessId = 6; CommandLine = "node.exe `"$project/resources/js/feishu-websocket.mjs`"" }
        [pscustomobject]@{ ProcessId = 7; CommandLine = "node.exe `"$project-other/resources/js/feishu-websocket.mjs`"" }
    } else {
        throw 'Unexpected process query'
    }
}

function Stop-Process {
    param($Id, [switch]$Force, $ErrorAction)
    $stopped.Add($Id)
}

& (Join-Path $project 'scripts\start-feishu.ps1') stop
if (($stopped | Sort-Object) -join ',' -ne '1,2,6') {
    throw "Unexpected matched processes: $stopped"
}
Write-Output 'Project isolation passed'
