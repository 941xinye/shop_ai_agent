<?php

namespace App\Agent\EnvironmentSetup;

use RuntimeException;

class ScriptExecutor
{
    public function __construct(private readonly ProcessRunner $processes) {}

    /**
     * 私钥和主机公钥写入临时文件，脚本通过 stdin 传入；命令行中不出现秘密。
     *
     * @param  array{host: string, port: int, username: string, private_key: string, host_public_key: string}  $connection
     * @return array{successful: bool, output: string, error: string}
     */
    public function ssh(array $connection, string $script, int $timeout = 300): array
    {
        $keyPath = tempnam(sys_get_temp_dir(), 'shopagent-key-');
        $hostsPath = tempnam(sys_get_temp_dir(), 'shopagent-hosts-');

        if ($keyPath === false || $hostsPath === false) {
            throw new RuntimeException('无法创建 SSH 临时凭证文件');
        }

        try {
            $hostKey = trim($connection['host_public_key']);

            if (preg_match('/^(?:ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp256) [A-Za-z0-9+\/=]+(?: [A-Za-z0-9_.@:-]+)?$/', $hostKey) !== 1) {
                throw new RuntimeException('SSH 主机公钥格式不正确');
            }

            file_put_contents($keyPath, rtrim($connection['private_key'])."\n", LOCK_EX);
            chmod($keyPath, 0600);
            $knownHost = $connection['port'] === 22 ? $connection['host'] : '['.$connection['host'].']:'.$connection['port'];
            file_put_contents($hostsPath, $knownHost.' '.$hostKey."\n", LOCK_EX);
            chmod($hostsPath, 0600);

            return $this->processes->run([
                'ssh', '-T',
                '-p', (string) $connection['port'],
                '-i', $keyPath,
                '-o', 'IdentitiesOnly=yes',
                '-o', 'BatchMode=yes',
                '-o', 'StrictHostKeyChecking=yes',
                '-o', 'UserKnownHostsFile='.$hostsPath,
                $connection['username'].'@'.$connection['host'],
                'bash', '-s',
            ], $script, $timeout);
        } finally {
            @unlink($keyPath);
            @unlink($hostsPath);
        }
    }

    /**
     * 已有测试环境使用预先登记的私钥和 known_hosts，不读取私钥进入模型或日志。
     *
     * @param  array{host: string, port: int, username: string, private_key_path: string, known_hosts_path: string}  $connection
     * @param  array<int, string>  $remoteCommand  远程执行命令，默认 bash -s；需要提权时传 sudo -n bash -s
     * @return array{successful: bool, output: string, error: string}
     */
    public function sshKeyFile(array $connection, string $script, int $timeout = 300, array $remoteCommand = ['bash', '-s']): array
    {
        if (! is_file($connection['private_key_path']) || ! is_readable($connection['private_key_path'])
            || ! is_file($connection['known_hosts_path']) || ! is_readable($connection['known_hosts_path'])) {
            throw new RuntimeException('SSH 私钥或 known_hosts 文件不存在，请先修复检测连接配置');
        }

        return $this->processes->run([
            'ssh', '-T',
            '-p', (string) $connection['port'],
            '-i', $connection['private_key_path'],
            '-o', 'IdentitiesOnly=yes',
            '-o', 'BatchMode=yes',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile='.$connection['known_hosts_path'],
            $connection['username'].'@'.$connection['host'],
            ...$remoteCommand,
        ], $script, $timeout);
    }

    /**
     * 本地 Hyper-V 固定脚本通过 stdin 传入，避免脚本内容进入进程参数。
     *
     * @return array{successful: bool, output: string, error: string}
     */
    public function localPowerShell(string $script, int $timeout = 300): array
    {
        return $this->processes->run([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', '-',
        ], $script, $timeout);
    }

    /**
     * WinRM 仅走 HTTPS，保留系统默认 CA 与主机名校验；密码和远程脚本只经 stdin。
     *
     * @param  array{host: string, port: int, username: string, password: string}  $connection
     * @return array{successful: bool, output: string, error: string}
     */
    public function winrm(array $connection, string $script, int $timeout = 300): array
    {
        $wrapper = <<<'POWERSHELL'
$ErrorActionPreference = 'Stop'
$payload = [Console]::In.ReadToEnd() | ConvertFrom-Json
$secure = ConvertTo-SecureString $payload.password -AsPlainText -Force
$credential = [PSCredential]::new($payload.username, $secure)
$scriptBlock = [ScriptBlock]::Create($payload.script)
Invoke-Command -ComputerName $payload.host -Port $payload.port -UseSSL -Credential $credential -ScriptBlock $scriptBlock
POWERSHELL;

        return $this->processes->run([
            'powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', $wrapper,
        ], json_encode([
            'host' => $connection['host'],
            'port' => $connection['port'],
            'username' => $connection['username'],
            'password' => $connection['password'],
            'script' => $script,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $timeout);
    }
}
