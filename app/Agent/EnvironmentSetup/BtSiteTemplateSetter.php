<?php

namespace App\Agent\EnvironmentSetup;

use RuntimeException;

/**
 * 测试环境（Hyper-V 宝塔虚拟机）默认模板站设置实现。
 *
 * 使用环境搭建阶段登记的 SSH 私钥与 known_hosts，脚本经 stdin 传入并以
 * sudo -n 提权执行：校验目标站点目录与 wp-config.php 后写入模板站标记，
 * 供后续一键建站未选择模板站时复用。
 */
class BtSiteTemplateSetter implements SiteTemplateSetter
{
    public function __construct(private readonly ScriptExecutor $scripts) {}

    public function setDefault(string $domain): void
    {
        if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $domain) !== 1
            || str_contains($domain, '..')) {
            throw new RuntimeException('模板站域名格式不正确');
        }

        $config = config('environment_setup.test', []);

        foreach (['host', 'port', 'username', 'private_key_path', 'known_hosts_path'] as $key) {
            if ((string) ($config[$key] ?? '') === '') {
                throw new RuntimeException('测试环境缺少 SSH 连接配置，无法设置模板站');
            }
        }

        $template = file_get_contents(resource_path('environment-setup/bt-set-template.sh'));

        if ($template === false) {
            throw new RuntimeException('无法读取模板站设置脚本模板');
        }

        $result = $this->scripts->sshKeyFile([
            'host' => (string) $config['host'],
            'port' => (int) $config['port'],
            'username' => (string) $config['username'],
            'private_key_path' => (string) $config['private_key_path'],
            'known_hosts_path' => (string) $config['known_hosts_path'],
        ], str_replace('{{domain}}', $domain, $template), 60, ['sudo', '-n', 'bash', '-s']);

        if (! $result['successful'] || ! str_contains($result['output'], 'SHOPAGENT_TEMPLATE_SET='.$domain)) {
            $reason = $result['error'] !== '' ? $result['error'] : $result['output'];

            throw new RuntimeException('设置模板站失败：'.mb_substr($reason, 0, 500));
        }
    }
}
