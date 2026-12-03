<?php

namespace App\Agent\EnvironmentSetup;

use App\Agent\Integrations\FeishuClient;
use App\Jobs\ProvisionSiteBuildJob;
use App\Models\SiteBuildRun;
use Throwable;

/**
 * 测试环境就绪后的新站点创建流程。
 *
 * 流程：飞书依次询问域名、站点标识与展示名 → 校验域名格式、唯一性与解析地址
 * → 在目标服务器创建站点（无模板时从头安装并登记为模板站）→ 写入自动生成的
 * 站点配置文件 → 收口建站任务。
 * 正式环境不走此流程，由用户在 config/services.php 手动添加。
 */
class TestStoreSiteSetup
{
    public const STEP_DOMAIN = 'site_domain';

    public const STEP_NAME = 'site_name';

    public const STEP_LABEL = 'site_label';

    public const STEP_TEMPLATE = 'site_template';

    /**
     * 域名必须是至少带一级后缀的主机名，拒绝 IP、空格、协议残留与连续点号。
     */
    private const DOMAIN_PATTERN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    public function __construct(
        private readonly GeneratedStoreSites $sites,
        private readonly FeishuClient $client,
        private readonly DomainResolver $resolver,
        private readonly SiteProvisioner $provisioner,
        private readonly EnvironmentSiteCatalog $catalog,
    ) {}

    /**
     * 测试环境就绪后进入域名收集步骤；域名必须解析到目标测试环境。
     */
    public function announce(SiteBuildRun $run): void
    {
        $host = $this->host($run);

        if ($host === '') {
            $run->forceFill([
                'status' => 'failed',
                'last_error' => '测试环境缺少主机地址，无法创建新站点。',
                'finished_at' => now(),
            ])->save();
            $this->client->sendText($run->chat_id, '测试环境缺少主机地址，无法创建新站点，请先检查环境配置。');

            return;
        }

        $run->forceFill(['wizard_step' => self::STEP_DOMAIN])->save();
        $this->client->sendText(
            $run->chat_id,
            "测试环境已就绪，本次将创建新站点。请回复要绑定的域名（例如 shop.example.com），域名需已解析到测试环境 {$host}。",
        );
    }

    /**
     * 根据当前向导步骤消费用户回复；未知步骤不处理，交回上层路由。
     */
    public function continue(SiteBuildRun $run, string $text, string $messageId): void
    {
        match ($run->wizard_step) {
            self::STEP_DOMAIN => $this->acceptDomain($run, $text, $messageId),
            self::STEP_NAME => $this->acceptName($run, trim($text), $messageId),
            self::STEP_LABEL => $this->acceptLabel($run, trim($text), $messageId),
            self::STEP_TEMPLATE => $this->acceptTemplate($run, trim($text), $messageId),
            default => null,
        };
    }

    /**
     * 域名允许直接输入或以站点 URL 形式输入，统一归一化为小写主机名。
     */
    private function acceptDomain(SiteBuildRun $run, string $input, string $messageId): void
    {
        $domain = $this->normalizeDomain($input);

        if ($domain === '' || preg_match(self::DOMAIN_PATTERN, $domain) !== 1) {
            $this->client->replyText($messageId, '域名格式不正确，请回复合法域名或站点地址（例如 shop.example.com 或 http://shop.example.com/）。');

            return;
        }

        $existing = $this->findSiteByDomain($domain);

        if ($existing !== null) {
            $this->client->replyText($messageId, "域名 {$domain} 已被站点 {$existing['name']} 使用，请换一个域名。");

            return;
        }

        $host = $this->host($run);

        if ($host === '') {
            $this->client->replyText($messageId, '测试环境缺少主机地址，无法校验域名解析，请先检查环境配置。');

            return;
        }

        $addresses = $this->resolver->resolve($domain);

        if ($addresses === []) {
            $this->client->replyText($messageId, "域名 {$domain} 无法解析，请先配置 DNS 解析到测试环境 {$host} 后再试。");

            return;
        }

        if (! in_array($host, $addresses, true)) {
            $this->client->replyText($messageId, "域名 {$domain} 未解析到测试环境 {$host}，请修正 DNS 后重试。");

            return;
        }

        $parameters = $run->parameters ?? [];
        $parameters['site_domain'] = $domain;
        $run->forceFill(['parameters' => $parameters, 'wizard_step' => self::STEP_NAME])->save();
        $this->client->replyText($messageId, '域名 '.$domain.' 已确认。请输入站点标识（小写字母开头，可含数字、下划线或短横线，例如 local）。');
    }

    private function acceptName(SiteBuildRun $run, string $name, string $messageId): void
    {
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $name) !== 1) {
            $this->client->replyText($messageId, '站点标识需以小写字母开头，仅含小写字母、数字、下划线或短横线，最多 32 位。');

            return;
        }

        if ($this->findSiteByName($name) !== null) {
            $this->client->replyText($messageId, "站点标识 {$name} 已存在，请换一个名称。");

            return;
        }

        $parameters = $run->parameters ?? [];
        $parameters['site_name'] = $name;
        $run->forceFill(['parameters' => $parameters, 'wizard_step' => self::STEP_LABEL])->save();
        $this->client->replyText($messageId, '请输入展示名，例如：新测试站。');
    }

    private function acceptLabel(SiteBuildRun $run, string $label, string $messageId): void
    {
        if ($label === '' || mb_strlen($label) > 64 || preg_match('/[\x00-\x1F\x7F]/u', $label) === 1) {
            $this->client->replyText($messageId, '展示名需为 1-64 个字符，且不能包含换行或控制字符。');

            return;
        }

        $parameters = $run->parameters ?? [];
        $name = (string) ($parameters['site_name'] ?? '');
        $domain = (string) ($parameters['site_domain'] ?? '');

        if ($domain === '') {
            $run->forceFill(['wizard_step' => self::STEP_DOMAIN])->save();
            $this->client->replyText($messageId, '请先回复站点域名。');

            return;
        }

        if ($name === '') {
            $run->forceFill(['wizard_step' => self::STEP_NAME])->save();
            $this->client->replyText($messageId, '请先回复站点标识。');

            return;
        }

        $parameters['site_label'] = $label;
        $run->forceFill([
            'parameters' => $parameters,
            'wizard_step' => self::STEP_TEMPLATE,
        ])->save();

        $names = array_values(array_filter(array_unique(array_map(
            static fn (array $site): string => (string) ($site['name'] ?? ''),
            $this->catalog->list('test'),
        ))));

        $hint = $names === [] ? '' : '可选站点标识：'.implode('、', array_slice($names, 0, 10)).'。';
        $this->client->replyText($messageId, '请选择模板站：回复站点标识，或回复「默认」使用默认模板站。'.$hint);
    }

    /**
     * 选择本次建站使用的模板站；回复「默认」时不指定模板，由服务器使用默认模板站。
     */
    private function acceptTemplate(SiteBuildRun $run, string $input, string $messageId): void
    {
        if ($input === '' || in_array(mb_strtolower($input), ['默认', 'default', '跳过', 'skip'], true)) {
            $this->dispatchProvisioning($run, $messageId, null);

            return;
        }

        $matches = $this->catalog->findByName('test', $input);

        if ($matches === []) {
            $this->client->replyText($messageId, "未找到站点标识 {$input}，请重新回复模板站标识，或回复「默认」使用默认模板站。");

            return;
        }

        $templateDomain = $this->hostOfUrl((string) ($matches[0]['url'] ?? ''));
        $siteDomain = (string) (($run->parameters ?? [])['site_domain'] ?? '');

        if ($templateDomain === '' || preg_match(self::DOMAIN_PATTERN, $templateDomain) !== 1) {
            $this->client->replyText($messageId, "模板站 {$input} 的访问地址不合法，请重新回复或回复「默认」。");

            return;
        }

        if ($templateDomain === $siteDomain) {
            $this->client->replyText($messageId, '新站点不能使用自身作为模板站，请重新回复或回复「默认」。');

            return;
        }

        $this->dispatchProvisioning($run, $messageId, $templateDomain);
    }

    /**
     * 模板站确定后进入队列创建；未选择模板时不写入参数，按默认模板站处理。
     */
    private function dispatchProvisioning(SiteBuildRun $run, string $messageId, ?string $templateDomain): void
    {
        $parameters = $run->parameters ?? [];

        if ($templateDomain === null) {
            unset($parameters['site_template_domain']);
        } else {
            $parameters['site_template_domain'] = $templateDomain;
        }

        $run->forceFill([
            'parameters' => $parameters,
            'status' => 'provisioning',
            'wizard_step' => null,
        ])->save();

        // 复制文件、导入数据库与重载 Nginx 耗时较长，必须离开飞书 Webhook 线程
        ProvisionSiteBuildJob::dispatch($run->uuid);
        $this->client->replyText($messageId, '正在创建站点 '.(string) ($parameters['site_domain'] ?? '').'，完成后会发送结果。');
    }

    /**
     * 队列中完成站点创建与配置写入；只处理仍处于 provisioning 的任务。
     */
    public function provision(SiteBuildRun $run): void
    {
        $parameters = $run->parameters ?? [];
        $name = (string) ($parameters['site_name'] ?? '');
        $domain = (string) ($parameters['site_domain'] ?? '');
        $label = (string) ($parameters['site_label'] ?? '');
        $templateDomain = (string) ($parameters['site_template_domain'] ?? '');

        if ($run->status !== 'provisioning' || $name === '' || $domain === '' || $label === '') {
            return;
        }

        try {
            // 先创建服务器站点，成功后才写入配置，避免出现无法访问的站点记录
            $provisioned = $this->provisioner->provision($domain, $name, $templateDomain !== '' ? $templateDomain : null);
        } catch (Throwable $e) {
            $this->failProvisioning($run, $e->getMessage() !== '' ? $e->getMessage() : '服务器站点创建失败');

            return;
        }

        // 创建期间任务可能被取消，状态变化后不再写入配置
        if ($run->fresh()->status !== 'provisioning') {
            return;
        }

        $site = $this->siteFromRun($run, $domain, $name, $label);

        try {
            $this->sites->put($site);
        } catch (Throwable $e) {
            $reason = $e->getMessage() !== '' ? $e->getMessage() : '无法写入站点配置';
            $this->transition($run, ['provisioning'], [
                'status' => 'failed',
                'wizard_step' => null,
                'last_error' => mb_substr('站点配置写入失败：'.$reason, 0, 1000),
                'finished_at' => now(),
            ]);
            $this->client->sendText(
                $run->chat_id,
                '服务器站点已创建，但站点配置写入失败：'.$reason.'。请修复配置目录权限后重新发起，或人工清理服务器站点。',
            );

            return;
        }

        if (! $this->transition($run, ['provisioning'], [
            'status' => 'succeeded',
            'wizard_step' => null,
            'finished_at' => now(),
        ])) {
            return;
        }

        $this->client->sendText($run->chat_id, sprintf(
            "已创建站点并写入站点配置：%s（%s），访问地址 %s。\n服务器站点目录、数据库与 Nginx 配置已创建；若服务以常驻队列运行，重启后生效。",
            $name,
            $label,
            (string) $site['url'],
        ).(($provisioned['template_created'] ?? false) === true
            ? "\n未发现可用的站点模板，本次已从头安装 WordPress/WooCommerce，并将该站点设为模板站，后续建站将复用该模板。"
            : ''));
    }

    private function failProvisioning(SiteBuildRun $run, string $reason): void
    {
        if (! $this->transition($run, ['provisioning'], [
            'status' => 'failed',
            'wizard_step' => null,
            'last_error' => mb_substr('站点创建失败：'.$reason, 0, 1000),
            'finished_at' => now(),
        ])) {
            return;
        }

        $this->client->sendText($run->chat_id, '站点创建失败：'.$reason.'。未写入站点配置，请修复后重新发起一键建站。');
    }

    /**
     * 只允许仍处于前置状态的任务消费结果，防止取消后旧任务覆盖状态。
     *
     * @param  array<int, string>  $fromStatuses
     * @param  array<string, mixed>  $attributes
     */
    private function transition(SiteBuildRun $run, array $fromStatuses, array $attributes): bool
    {
        $run->forceFill($attributes);
        $updated = SiteBuildRun::query()
            ->whereKey($run->getKey())
            ->whereIn('status', $fromStatuses)
            ->update($run->getDirty());
        $run->refresh();

        return $updated === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function siteFromRun(SiteBuildRun $run, string $domain, string $name, string $label): array
    {
        $result = $run->result ?? [];
        $defaults = (array) config('environment_setup.test.site', []);

        return [
            'name' => $name,
            'label' => $label,
            'driver' => (string) ($defaults['driver'] ?? 'woocommerce'),
            'currency' => (string) ($defaults['currency'] ?? 'USD'),
            'url' => 'http://'.$domain.'/',
            'consumer_key' => '',
            'consumer_secret' => '',
            'timeout' => 15,
            'webhook_secret' => '',
            'ipaddr' => $this->host($run),
            'bt_domain' => (string) ($result['panel_url'] ?? ''),
        ];
    }

    /**
     * 测试环境主机地址以实时检测结果为准，缺失时回退到环境配置。
     */
    private function host(SiteBuildRun $run): string
    {
        $host = (string) (($run->result ?? [])['host'] ?? '');

        return $host !== '' ? $host : (string) config('environment_setup.test.host', '');
    }

    /**
     * 接受裸域名或带协议/路径的站点地址，只保留主机名部分。
     */
    private function normalizeDomain(string $input): string
    {
        $value = trim($input);

        if ($value === '') {
            return '';
        }

        $host = str_contains($value, '://')
            ? parse_url($value, PHP_URL_HOST)
            : parse_url('http://'.$value, PHP_URL_HOST);

        return is_string($host) ? mb_strtolower($host) : '';
    }

    /**
     * 域名在当前测试环境内必须唯一，生成配置与静态测试站点都参与比对。
     *
     * @return array<string, mixed>|null
     */
    private function findSiteByDomain(string $domain): ?array
    {
        foreach ($this->catalog->list('test') as $site) {
            if ($this->hostOfUrl($site['url']) === $domain) {
                return $site;
            }
        }

        return null;
    }

    /**
     * 站点标识在当前配置内必须唯一，生成配置与静态配置都参与比对。
     *
     * @return array<string, mixed>|null
     */
    private function findSiteByName(string $name): ?array
    {
        $matches = $this->catalog->findByName('test', $name);

        if ($matches !== []) {
            return $matches[0];
        }

        foreach ((array) config('services.store.sites', []) as $site) {
            if (is_array($site) && (string) ($site['name'] ?? '') === $name) {
                return $site;
            }
        }

        return null;
    }

    private function hostOfUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? mb_strtolower($host) : '';
    }
}
