<?php

namespace App\Agent\EnvironmentSetup;

use RuntimeException;

/**
 * 测试环境（Hyper-V 宝塔虚拟机）站点创建实现。
 *
 * 使用环境搭建阶段登记的 SSH 私钥与 known_hosts，脚本经 stdin 传入并以
 * sudo -n 提权执行：复制模板站点、创建数据库与数据库用户、写入 wp-config、
 * 导入模板数据并生成 Nginx 配置。建站时可选指定模板站，未指定则使用
 * 默认模板站；无可用模板时脚本会从头安装 WordPress 与 WooCommerce，
 * 并把该站点登记为后续建站使用的模板站。
 * 脚本不会输出数据库密码。
 */
class BtSiteProvisioner implements SiteProvisioner
{
    public function __construct(private readonly ScriptExecutor $scripts) {}

    /**
     * @return array{template_created: bool, template_domain: string}
     */
    public function provision(string $domain, string $siteName, ?string $templateDomain = null): array
    {
        if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $domain) !== 1
            || str_contains($domain, '..')) {
            throw new RuntimeException('站点域名格式不正确');
        }

        // 站点标识会写入远程脚本作为后台管理员用户名，与建站向导使用同一规则
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $siteName) !== 1) {
            throw new RuntimeException('站点标识格式不正确');
        }

        $config = config('environment_setup.test', []);

        foreach (['host', 'port', 'username', 'private_key_path', 'known_hosts_path'] as $key) {
            if ((string) ($config[$key] ?? '') === '') {
                throw new RuntimeException('测试环境缺少 SSH 连接配置，无法创建服务器站点');
            }
        }

        $templateExplicit = $templateDomain !== null && trim($templateDomain) !== '';

        if ($templateExplicit) {
            $templateDomain = trim($templateDomain);

            if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $templateDomain) !== 1
                || str_contains($templateDomain, '..')) {
                throw new RuntimeException('所选模板站域名格式不正确');
            }

            $templateRoot = '/www/wwwroot/'.$templateDomain;
        } else {
            $templateRoot = $this->templateRoot($config);
            $templateDomain = $this->templateDomain($config);
        }

        $template = file_get_contents(resource_path('environment-setup/bt-create-site.sh'));

        if ($template === false) {
            throw new RuntimeException('无法读取站点创建脚本模板');
        }

        $script = str_replace(
            ['{{domain}}', '{{template_root}}', '{{template_domain}}', '{{template_explicit}}', '{{site_name}}'],
            [$domain, $templateRoot, $templateDomain, $templateExplicit ? '1' : '0', $siteName],
            $template,
        );

        $result = $this->scripts->sshKeyFile([
            'host' => (string) $config['host'],
            'port' => (int) $config['port'],
            'username' => (string) $config['username'],
            'private_key_path' => (string) $config['private_key_path'],
            'known_hosts_path' => (string) $config['known_hosts_path'],
        ], $script, 600, ['sudo', '-n', 'bash', '-s']);

        if (! $result['successful'] || ! str_contains($result['output'], 'SHOPAGENT_SITE_CREATED='.$domain)) {
            $reason = $result['error'] !== '' ? $result['error'] : $result['output'];

            throw new RuntimeException('服务器站点创建失败：'.mb_substr($reason, 0, 500));
        }

        $usedTemplateDomain = '';
        if (preg_match('/^SHOPAGENT_SITE_TEMPLATE=([A-Za-z0-9.-]+)\s*$/m', $result['output'], $matches) === 1) {
            $usedTemplateDomain = $matches[1];
        }

        return [
            'template_created' => str_contains($result['output'], 'SHOPAGENT_SITE_TEMPLATE_SOURCE=fresh'),
            'template_domain' => $usedTemplateDomain,
        ];
    }

    /**
     * 模板站点目录：优先读取配置，缺省按测试环境主域名推导到 /www/wwwroot 下。
     *
     * @param  array<string, mixed>  $config
     */
    private function templateRoot(array $config): string
    {
        $configured = trim((string) ($config['site_template_path'] ?? ''));

        if ($configured === '') {
            $configured = '/www/wwwroot/'.$this->templateDomain($config);
        }

        $configured = rtrim($configured, '/');

        // 脚本会直接拼接该路径，只允许绝对路径与安全字符，避免命令注入
        if (preg_match('/^\/[A-Za-z0-9._\/-]+$/', $configured) !== 1 || str_contains($configured, '..')) {
            throw new RuntimeException('站点模板路径不合法');
        }

        return $configured;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function templateDomain(array $config): string
    {
        $domain = trim((string) ($config['site_template_domain'] ?? ''));

        if ($domain === '') {
            $domain = trim((string) ($config['domain'] ?? ''));
        }

        if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?$/', $domain) !== 1
            || str_contains($domain, '..')) {
            throw new RuntimeException('站点模板域名配置不合法');
        }

        return $domain;
    }
}
