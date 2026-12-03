<?php

namespace App\Agent\EnvironmentSetup;

use App\Models\EnvironmentSetupRun;
use InvalidArgumentException;
use RuntimeException;

/**
 * 仅从固定模板和已校验白名单参数生成计划，不接受模型生成的 Shell。
 */
class EnvironmentPlanFactory
{
    /**
     * @return array<string, mixed>
     */
    public function make(EnvironmentSetupRun $run): array
    {
        if ($run->platform === 'hyperv_bt') {
            return $this->hypervPlan($run);
        }

        $parameters = $run->parameters ?? [];
        $domain = $this->domain((string) ($parameters['domain'] ?? ''));
        $host = $this->host((string) ($parameters['host'] ?? ''));
        $port = (int) ($parameters['port'] ?? 0);
        $username = (string) ($parameters['username'] ?? '');

        if ($port < 1 || $port > 65535 || preg_match('/^[A-Za-z0-9_.\\\\-]{1,64}$/', $username) !== 1) {
            throw new InvalidArgumentException('环境搭建参数不完整或格式不正确');
        }

        [$template, $transport, $name] = match ($run->platform) {
            'bt' => ['bt.sh', 'ssh', '安装并校验宝塔环境'],
            'cpanel' => ['cpanel.sh', 'ssh', '安装并校验 cPanel 环境'],
            'windows' => ['windows.ps1', 'winrm', '安装并校验 IIS/PHP 环境'],
            default => throw new InvalidArgumentException('没有可用的固定环境模板'),
        };

        $script = $this->render($template, [
            'domain' => $domain,
            'username' => $username,
        ], $transport === 'winrm' ? 'powershell' : 'shell');

        return [
            'version' => 1,
            'environment' => $run->environment,
            'platform' => $run->platform,
            'parameters' => [
                'domain' => $domain,
                'host' => $host,
                'port' => $port,
                'username' => $username,
            ],
            'steps' => [[
                'id' => 'bootstrap',
                'name' => $name,
                'transport' => $transport,
                'script' => $script,
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function hypervPlan(EnvironmentSetupRun $run): array
    {
        $test = config('environment_setup.test', []);
        $vm = $test['vm'] ?? [];
        $name = (string) ($vm['name'] ?? '');
        $baseVhdx = (string) ($vm['base_vhdx'] ?? '');
        $seedIso = (string) ($vm['seed_iso'] ?? '');
        $switch = (string) ($vm['switch'] ?? '');
        $memory = (int) ($vm['memory'] ?? 0);
        $vcpu = (int) ($vm['vcpu'] ?? 0);
        $domain = $this->domain((string) ($test['domain'] ?? ''));
        $sshPort = (int) ($test['port'] ?? 0);
        $sshUsername = (string) ($test['username'] ?? '');
        $privateKeyPath = (string) ($test['private_key_path'] ?? '');
        $hostPublicKey = trim((string) ($vm['host_public_key'] ?? ''));
        $readinessTimeout = (int) ($vm['readiness_timeout'] ?? 1800);
        $readinessInterval = (int) ($vm['readiness_interval'] ?? 15);

        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name) !== 1
            || ! str_ends_with(strtolower($baseVhdx), '.vhdx')
            || ! str_ends_with(strtolower($seedIso), '.iso')
            || $switch === '' || preg_match('/[\r\n]/', $switch) === 1
            || $memory < 536870912 || $vcpu < 1 || $vcpu > 32
            || $sshPort < 1 || $sshPort > 65535
            || preg_match('/^[A-Za-z0-9_.\\\\-]{1,64}$/', $sshUsername) !== 1
            || $privateKeyPath === '' || preg_match('/[\r\n]/', $privateKeyPath) === 1
            || preg_match('/^(?:ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp256) [A-Za-z0-9+\/=]+(?: [A-Za-z0-9_.@:-]+)?$/', $hostPublicKey) !== 1
            || $readinessTimeout < 0 || $readinessTimeout > 3600
            || $readinessInterval < 0 || $readinessInterval > 300) {
            throw new InvalidArgumentException('Hyper-V 模板需要合法的 VM、镜像、SSH 主机公钥和健康验收参数');
        }

        $parameters = [
            'vm_name' => $name,
            'base_vhdx' => $baseVhdx,
            'seed_iso' => $seedIso,
            'switch' => $switch,
            'memory' => $memory,
            'vcpu' => $vcpu,
            'domain' => $domain,
            'public_url' => (string) ($test['public_url'] ?? ''),
            'panel_url' => (string) ($test['panel_url'] ?? ''),
            'ssh_port' => $sshPort,
            'ssh_username' => $sshUsername,
            'private_key_path' => $privateKeyPath,
            'host_public_key' => $hostPublicKey,
            'readiness_timeout' => $readinessTimeout,
            'readiness_interval' => $readinessInterval,
        ];
        $script = $this->render('hyperv-bt.ps1', array_map(strval(...), $parameters), 'powershell');

        return [
            'version' => 1,
            'environment' => $run->environment,
            'platform' => 'hyperv_bt',
            'parameters' => $parameters,
            'requirements' => ['预先准备含宝塔初始化 cloud-init 的 Seed ISO', '所有操作仅针对新 VM，禁止覆盖同名 VM'],
            'steps' => [[
                'id' => 'create-vm',
                'name' => '创建缺失的 Hyper-V 宝塔测试虚拟机（不覆盖同名 VM）',
                'transport' => 'local_powershell',
                'script' => $script,
            ]],
        ];
    }

    /**
     * @param  array<string, string>  $parameters
     */
    private function render(string $template, array $parameters, string $dialect): string
    {
        $path = resource_path('environment-setup/'.$template);
        $source = file_get_contents($path);

        if ($source === false) {
            throw new RuntimeException('无法读取固定环境模板');
        }

        $rendered = preg_replace_callback('/{{\s*([a-z_]+)\s*}}/', function (array $matches) use ($parameters, $dialect): string {
            $key = $matches[1];

            if (! array_key_exists($key, $parameters)) {
                throw new InvalidArgumentException('模板包含未声明的参数');
            }

            return $dialect === 'powershell'
                ? "'".str_replace("'", "''", $parameters[$key])."'"
                : escapeshellarg($parameters[$key]);
        }, $source);

        if (! is_string($rendered) || str_contains($rendered, '{{')) {
            throw new RuntimeException('环境模板渲染失败');
        }

        return $rendered;
    }

    private function domain(string $value): string
    {
        if (strlen($value) > 253
            || filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || str_contains($value, '..')) {
            throw new InvalidArgumentException('域名格式不正确');
        }

        return $value;
    }

    private function host(string $value): string
    {
        if (filter_var($value, FILTER_VALIDATE_IP) === false) {
            $this->domain($value);
        }

        return $value;
    }
}
