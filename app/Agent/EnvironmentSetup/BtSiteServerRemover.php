<?php

namespace App\Agent\EnvironmentSetup;

use RuntimeException;

/**
 * 测试环境（Hyper-V 宝塔虚拟机）站点删除实现。
 *
 * 使用环境搭建阶段登记的 SSH 私钥与 known_hosts，脚本经 stdin 传入，
 * 只删除指定域名对应的站点配置、站点目录与 wp-config 声明的数据库。
 */
class BtSiteServerRemover implements SiteServerRemover
{
    public function __construct(private readonly ScriptExecutor $scripts) {}

    public function remove(string $domain): void
    {
        if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $domain) !== 1
            || str_contains($domain, '..')) {
            throw new RuntimeException('站点域名格式不正确');
        }

        $config = config('environment_setup.test', []);

        foreach (['host', 'port', 'username', 'private_key_path', 'known_hosts_path'] as $key) {
            if ((string) ($config[$key] ?? '') === '') {
                throw new RuntimeException('测试环境缺少 SSH 连接配置，无法删除服务器站点');
            }
        }

        $template = file_get_contents(resource_path('environment-setup/bt-delete-site.sh'));

        if ($template === false) {
            throw new RuntimeException('无法读取站点删除脚本模板');
        }

        $result = $this->scripts->sshKeyFile([
            'host' => (string) $config['host'],
            'port' => (int) $config['port'],
            'username' => (string) $config['username'],
            'private_key_path' => (string) $config['private_key_path'],
            'known_hosts_path' => (string) $config['known_hosts_path'],
        ], str_replace('{{domain}}', $domain, $template), 120, ['sudo', '-n', 'bash', '-s']);

        if (! $result['successful'] || ! str_contains($result['output'], 'SHOPAGENT_SITE_DELETED='.$domain)) {
            $reason = $result['error'] !== '' ? $result['error'] : $result['output'];

            throw new RuntimeException('服务器站点删除失败：'.mb_substr($reason, 0, 500));
        }
    }
}
