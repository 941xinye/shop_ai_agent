<?php

namespace App\Agent\EnvironmentSetup;

use App\Agent\Integrations\FeishuClient;
use App\Models\SiteBuildRun;

/**
 * 测试环境就绪后的站点配置补充流程。
 *
 * 流程：飞书询问站点标识与展示名 → 写入自动生成的站点配置文件。
 * 正式环境不走此流程，由用户在 config/services.php 手动添加。
 */
class TestStoreSiteSetup
{
    public const STEP_NAME = 'site_name';

    public const STEP_LABEL = 'site_label';

    public function __construct(
        private readonly GeneratedStoreSites $sites,
        private readonly FeishuClient $client,
    ) {}

    /**
     * 测试环境就绪后调用：已有同地址站点直接复用，否则询问站点标识。
     */
    public function announce(SiteBuildRun $run): void
    {
        $url = $this->url($run);

        if ($url === '') {
            $this->client->sendText($run->chat_id, '测试环境缺少访问地址，无法自动生成站点配置，请手动添加到 config/services.php。');

            return;
        }

        $generated = $this->sites->findByUrl($url);

        if ($generated !== null) {
            $refreshed = array_merge($generated, [
                'url' => $url,
                'ipaddr' => (string) (($run->result ?? [])['host'] ?? ''),
                'bt_domain' => (string) (($run->result ?? [])['panel_url'] ?? ''),
            ]);
            $this->sites->put($refreshed);
            $this->client->sendText($run->chat_id, sprintf(
                '站点配置已存在并已更新地址信息：%s（%s）。',
                (string) ($refreshed['name'] ?? ''),
                (string) ($refreshed['label'] ?? ''),
            ));

            return;
        }

        $existing = $this->findConfiguredByUrl($url);

        if ($existing !== null) {
            $this->client->sendText($run->chat_id, sprintf(
                '站点配置已存在：%s（%s），如需修改地址请手动编辑 config/services.php。',
                (string) ($existing['name'] ?? ''),
                (string) ($existing['label'] ?? ''),
            ));

            return;
        }

        $run->forceFill(['wizard_step' => self::STEP_NAME])->save();
        $this->client->sendText(
            $run->chat_id,
            '测试环境已就绪。请回复站点标识（小写字母开头，可含数字、下划线或短横线，例如 local），用于写入 config/services.php 的站点配置。',
        );
    }

    public function continue(SiteBuildRun $run, string $text, string $messageId): void
    {
        if ($run->wizard_step === self::STEP_NAME) {
            $this->acceptName($run, trim($text), $messageId);

            return;
        }

        $this->acceptLabel($run, trim($text), $messageId);
    }

    private function acceptName(SiteBuildRun $run, string $name, string $messageId): void
    {
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $name) !== 1) {
            $this->client->replyText($messageId, '站点标识需以小写字母开头，仅含小写字母、数字、下划线或短横线，最多 32 位。');

            return;
        }

        if ($this->findConfiguredByName($name) !== null) {
            $this->client->replyText($messageId, "站点标识 {$name} 已存在，请换一个名称。");

            return;
        }

        $url = $this->url($run);
        $existing = $this->findConfiguredByUrl($url);

        if ($existing !== null && (string) ($existing['name'] ?? '') !== $name) {
            $run->forceFill(['wizard_step' => null])->save();
            $this->client->replyText($messageId, sprintf(
                '该地址已存在站点 %s（%s），无需重复添加。',
                (string) ($existing['name'] ?? ''),
                (string) ($existing['label'] ?? ''),
            ));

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

        $name = (string) (($run->parameters ?? [])['site_name'] ?? '');

        if ($name === '') {
            $run->forceFill(['wizard_step' => self::STEP_NAME])->save();
            $this->client->replyText($messageId, '请先回复站点标识。');

            return;
        }

        $site = $this->siteFromRun($run, $name, $label);
        $this->sites->put($site);

        $run->forceFill(['wizard_step' => null])->save();
        $this->client->replyText($messageId, sprintf(
            "已写入站点配置：%s（%s），地址 %s。\n站点配置位于 config/services.php 合并的生成文件中；若服务以常驻队列运行，重启后生效。",
            $name,
            $label,
            (string) $site['url'],
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function siteFromRun(SiteBuildRun $run, string $name, string $label): array
    {
        $result = $run->result ?? [];
        $defaults = (array) config('environment_setup.test.site', []);

        return [
            'name' => $name,
            'label' => $label,
            'driver' => (string) ($defaults['driver'] ?? 'woocommerce'),
            'currency' => (string) ($defaults['currency'] ?? 'USD'),
            'url' => $this->url($run),
            'consumer_key' => '',
            'consumer_secret' => '',
            'timeout' => 15,
            'webhook_secret' => '',
            'ipaddr' => (string) ($result['host'] ?? ''),
            'bt_domain' => (string) ($result['panel_url'] ?? ''),
        ];
    }

    private function url(SiteBuildRun $run): string
    {
        $url = (string) (($run->result ?? [])['public_url'] ?? '');

        if ($url !== '') {
            return $url;
        }

        $domain = (string) config('environment_setup.test.domain', '');

        return $domain === '' ? '' : 'http://'.$domain.'/';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findConfiguredByName(string $name): ?array
    {
        foreach ((array) config('services.store.sites', []) as $site) {
            if (is_array($site) && (string) ($site['name'] ?? '') === $name) {
                return $site;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findConfiguredByUrl(string $url): ?array
    {
        $target = rtrim(mb_strtolower(trim($url)), '/');

        if ($target === '') {
            return null;
        }

        foreach ((array) config('services.store.sites', []) as $site) {
            if (is_array($site) && rtrim(mb_strtolower(trim((string) ($site['url'] ?? ''))), '/') === $target) {
                return $site;
            }
        }

        return null;
    }
}
