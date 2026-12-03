<?php

namespace App\Agent\EnvironmentSetup;

use App\Models\EnvironmentSetupRun;
use RuntimeException;
use Throwable;

class HyperVBtAdapter implements EnvironmentAdapter
{
    public function __construct(
        private readonly ScriptExecutor $scripts,
        private readonly EnvironmentPlanFactory $plans,
        private readonly PlannedEnvironmentExecutor $executor,
    ) {}

    public function inspect(EnvironmentSetupRun $run): array
    {
        return $this->inspectCurrent();
    }

    /**
     * 只读检查当前配置的测试虚拟机，供环境搭建与一键建站共用。
     *
     * @return array{state: string, details: array<string, mixed>}
     */
    public function inspectCurrent(): array
    {
        $config = config('environment_setup.test', []);

        if ((string) ($config['host'] ?? '') === '') {
            return ['state' => 'missing', 'details' => ['message' => '尚未配置可复用的测试虚拟机']];
        }

        $script = <<<'BASH'
set -Eeuo pipefail
systemctl is-active --quiet nginx
systemctl is-active --quiet mysql
test -d /www/server/panel
php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);'
BASH;
        $script .= "\ncurl --fail --silent --show-error --max-time 15 -H 'Host: ".str_replace("'", "'\\''", (string) $config['domain'])."' http://127.0.0.1/ >/dev/null\n";

        try {
            $result = $this->scripts->sshKeyFile([
                'host' => (string) $config['host'],
                'port' => (int) $config['port'],
                'username' => (string) $config['username'],
                'private_key_path' => (string) $config['private_key_path'],
                'known_hosts_path' => (string) $config['known_hosts_path'],
            ], $script, 60);
        } catch (Throwable $e) {
            return ['state' => 'repair', 'details' => ['message' => $e->getMessage()]];
        }

        if (! $result['successful']) {
            return ['state' => 'repair', 'details' => [
                'message' => $result['error'] !== '' ? $result['error'] : $result['output'],
            ]];
        }

        return ['state' => 'healthy', 'details' => [
            'message' => '现有 Hyper-V 宝塔环境健康，已复用，未创建或恢复快照。',
            'host' => (string) $config['host'],
            'public_url' => (string) ($config['public_url'] ?? ''),
            'panel_url' => (string) ($config['panel_url'] ?? ''),
        ]];
    }

    public function plan(EnvironmentSetupRun $run): array
    {
        return $this->plans->make($run);
    }

    public function execute(EnvironmentSetupRun $run, ?array $credentials): array
    {
        $result = $this->executor->execute($run, $credentials);
        $parameters = $run->plan['parameters'] ?? [];
        $output = (string) ($result['steps'][0]['output'] ?? '');

        if (preg_match('/SHOPAGENT_VM_ADDRESS=([^\r\n]+)/', $output, $matches) !== 1
            || filter_var(trim($matches[1]), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('新建虚拟机未返回有效 IPv4 地址，不能开始健康验收');
        }

        foreach (['domain', 'ssh_port', 'ssh_username', 'private_key_path', 'host_public_key', 'readiness_timeout', 'readiness_interval'] as $key) {
            if (! isset($parameters[$key])) {
                throw new RuntimeException('执行计划缺少新虚拟机健康验收参数');
            }
        }

        return $this->awaitReadiness($result, $parameters, trim($matches[1]));
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function awaitReadiness(array $result, array $parameters, string $address): array
    {
        $port = (int) $parameters['ssh_port'];
        $knownHost = $port === 22 ? $address : '['.$address.']:'.$port;
        $knownHostsPath = tempnam(sys_get_temp_dir(), 'shopagent-new-vm-hosts-');

        if ($knownHostsPath === false) {
            throw new RuntimeException('无法创建新虚拟机临时 known_hosts');
        }

        $startedAt = microtime(true);
        $timeout = (int) $parameters['readiness_timeout'];
        $interval = (int) $parameters['readiness_interval'];
        $lastError = '初始化尚未完成';
        $script = "timeout 20 cloud-init status --wait >/dev/null\n".$this->newVmHealthScript((string) $parameters['domain']);

        try {
            if (file_put_contents($knownHostsPath, $knownHost.' '.$parameters['host_public_key']."\n", LOCK_EX) === false) {
                throw new RuntimeException('无法写入新虚拟机临时 known_hosts');
            }
            chmod($knownHostsPath, 0600);

            while (true) {
                try {
                    $probe = $this->scripts->sshKeyFile([
                        'host' => $address,
                        'port' => $port,
                        'username' => (string) $parameters['ssh_username'],
                        'private_key_path' => (string) $parameters['private_key_path'],
                        'known_hosts_path' => $knownHostsPath,
                    ], $script, 30);

                    if ($probe['successful']) {
                        return array_merge($result, [
                            'message' => '新建 Hyper-V 宝塔环境已通过健康验收。',
                            'host' => $address,
                            'public_url' => (string) ($parameters['public_url'] ?? ''),
                            'panel_url' => (string) ($parameters['panel_url'] ?? ''),
                        ]);
                    }

                    $lastError = $probe['error'] !== '' ? $probe['error'] : $probe['output'];
                } catch (Throwable $e) {
                    $lastError = $e->getMessage();
                }

                $remaining = $timeout - (microtime(true) - $startedAt);
                if ($remaining <= 0 || $interval === 0) {
                    break;
                }

                sleep((int) min($interval, max(1, ceil($remaining))));
            }
        } finally {
            @unlink($knownHostsPath);
        }

        throw new RuntimeException('新建虚拟机未在时限内通过健康验收：'.mb_substr($lastError, 0, 500));
    }

    private function newVmHealthScript(string $domain): string
    {
        $script = <<<'BASH'
set -Eeuo pipefail
systemctl is-active --quiet nginx
systemctl is-active --quiet mysql
test -d /www/server/panel
php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);'
BASH;

        return $script."\ncurl --fail --silent --show-error --max-time 15 -H 'Host: ".str_replace("'", "'\\''", $domain)."' http://127.0.0.1/ >/dev/null\n";
    }
}
