$ErrorActionPreference = 'Stop'
$VmName = {{vm_name}}
$BaseVhdx = {{base_vhdx}}
$SeedIso = {{seed_iso}}
$SwitchName = {{switch}}
$MemoryBytes = {{memory}}
$VCpu = {{vcpu}}

if (-not ([Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw '需要管理员权限创建 Hyper-V 测试虚拟机'
}
if (Get-VM -Name $VmName -ErrorAction SilentlyContinue) {
    throw '同名虚拟机已存在。为避免破坏现有环境，停止创建；请配置健康检测连接或更换虚拟机名称。'
}
if (-not (Test-Path -LiteralPath $BaseVhdx)) { throw '基础 VHDX 不存在' }
if (-not (Test-Path -LiteralPath $SeedIso)) { throw 'cloud-init Seed ISO 不存在' }

$VmRoot = Join-Path $env:ProgramData "ShopAIAgent\VM\$VmName"
$DiskPath = Join-Path $VmRoot 'system.vhdx'
New-Item -ItemType Directory -Path $VmRoot -Force | Out-Null
New-VHD -Path $DiskPath -Differencing -ParentPath $BaseVhdx | Out-Null
New-VM -Name $VmName -Generation 2 -MemoryStartupBytes $MemoryBytes -SwitchName $SwitchName -Path $VmRoot -NoVHD | Out-Null
Add-VMHardDiskDrive -VMName $VmName -Path $DiskPath
Add-VMDvdDrive -VMName $VmName -Path $SeedIso
Set-VMProcessor -VMName $VmName -Count $VCpu
Set-VMMemory -VMName $VmName -DynamicMemoryEnabled $false
Set-VM -Name $VmName -AutomaticCheckpointsEnabled $false
Set-VMFirmware -VMName $VmName -EnableSecureBoot $false
Start-VM -Name $VmName

$AddressDeadline = (Get-Date).AddMinutes(5)
$VmAddress = $null
while ((Get-Date) -lt $AddressDeadline) {
    $CurrentVm = Get-VM -Name $VmName -ErrorAction Stop
    if ($CurrentVm.State -ne 'Running') {
        throw "新虚拟机 $($VmName) 未保持运行状态"
    }

    $Addresses = @(
        Get-VMNetworkAdapter -VMName $VmName |
            ForEach-Object { $_.IPAddresses } |
            Where-Object { $_ -match '^\d{1,3}(\.\d{1,3}){3}$' -and -not $_.StartsWith('169.254.') } |
            Select-Object -First 1
    )
    if ($Addresses.Count -gt 0) {
        $VmAddress = [string] $Addresses[0]
        break
    }
    Start-Sleep -Seconds 5
}
if ([string]::IsNullOrWhiteSpace($VmAddress)) {
    throw '新虚拟机在 5 分钟内未取得可用 IPv4 地址，未报告环境就绪'
}

Write-Output "SHOPAGENT_VM_ADDRESS=$VmAddress"
Write-Output "已创建并启动 $VmName；必须继续通过新 VM 的 SSH 健康验收。"
