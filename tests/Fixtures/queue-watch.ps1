$ErrorActionPreference = 'Stop'
$project = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
. (Join-Path $project 'scripts\queue-watch.ps1')
$state = @{ index = 0; starts = 0; delays = @() }
$observations = @(Invoke-QueueWatch -Probe {
    $state.index++
    switch ($state.index) {
        1 { throw 'boot failed' }
        2 { 'unhealthy probe_failed:Illuminate\Database\QueryException' }
        3 { 'unhealthy probe_failed:Illuminate\Database\QueryException' }
        4 { 'unhealthy probe_failed:Illuminate\Database\QueryException' }
        5 { 'unhealthy scheduler_missing default:worker_missing' }
        6 { 'healthy' }
        7 { 'unhealthy probe_failed:Illuminate\Database\QueryException' }
    }
} -EnsureRunning { $state.starts++ } -Wait {
    param($seconds)
    $state.delays += $seconds
    return $state.index -ge 7
})
if ($state.starts -ne 2) { throw "Unexpected service checks: $($state.starts)" }
if (($state.delays -join ',') -ne '30,60,120,120,30,30,30') { throw "Unexpected delays: $($state.delays)" }
if ($observations.Count -ne 7 -or $observations[5] -notmatch ' healthy$') { throw 'Missing samples' }
$state = @{ delays = @() }
Invoke-QueueWatch -Probe { 'unhealthy scheduler_missing' } -EnsureRunning {
    throw 'Unable to launch worker'
} -Wait {
    param($seconds)
    $state.delays += $seconds
    return $state.delays.Count -eq 3
} | Out-Null
if (($state.delays -join ',') -ne '30,60,120') { throw "Launch failure delays: $($state.delays)" }
'Queue watch recovery passed'
