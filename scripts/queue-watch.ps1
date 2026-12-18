function Invoke-QueueWatch {
    param([scriptblock]$Probe, [scriptblock]$EnsureRunning, [scriptblock]$Wait)
    $delay = 30
    do {
        try {
            $status = & $Probe
            if ($status -match 'probe_failed:') {
                $next = [Math]::Min(120, $delay * 2)
            } else {
                & $EnsureRunning
                $delay = $next = 30
            }
        } catch {
            $status = "unhealthy watch_failed:$($_.Exception.GetType().Name)"
            $next = [Math]::Min(120, $delay * 2)
        }
        Write-Output "$(Get-Date -Format o) $status"
        if (& $Wait $delay) { break }
        $delay = $next
    } while ($true)
}
