<?php

namespace App\Agent\EnvironmentSetup;

use App\Models\SiteBuildRun;

/**
 * 一键建站的飞书卡片。
 */
class SiteBuildCardBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function statusCard(SiteBuildRun $run): array
    {
        $result = $run->result ?? [];
        $environment = $run->environment === 'production' ? '正式环境' : '测试环境';
        $lines = [
            '目标环境：'.$environment,
            (string) ($result['message'] ?? $run->last_error ?? '正在按当前默认环境执行建站流程'),
        ];

        $config = $result['config'] ?? null;

        if (is_array($config)) {
            $lines[] = '建议站点配置（请手动添加到 config/services.php 的 sites 列表）：';
            $lines[] = 'url：'.(string) ($config['url'] ?? '');
            $lines[] = 'ipaddr：'.(string) ($config['ipaddr'] ?? '');
        }

        $elements = [$this->text(implode("\n", $lines))];

        if ($run->status === 'failed') {
            $elements[] = [
                'tag' => 'action',
                'actions' => [$this->button('重试', 'site_build_retry', $run, 'primary')],
            ];
        }

        $title = match ($run->status) {
            'verifying' => '正在校验环境是否就绪',
            'succeeded' => '建站已完成',
            'failed' => '一键建站需要处理',
            default => '一键建站',
        };

        return $this->card($title, $elements, $run->status === 'failed' ? 'red' : ($run->status === 'succeeded' ? 'green' : 'blue'));
    }

    /**
     * @param  array<int, array<string, mixed>>  $elements
     * @return array<string, mixed>
     */
    private function card(string $title, array $elements, string $template = 'blue'): array
    {
        return [
            'config' => ['wide_screen_mode' => true],
            'header' => [
                'template' => $template,
                'title' => ['tag' => 'plain_text', 'content' => $title],
            ],
            'elements' => $elements,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $content): array
    {
        return ['tag' => 'div', 'text' => ['tag' => 'lark_md', 'content' => $content]];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function button(string $text, string $action, SiteBuildRun $run, string $type, array $extra = []): array
    {
        return [
            'tag' => 'button',
            'text' => ['tag' => 'plain_text', 'content' => $text],
            'type' => $type,
            'value' => array_merge($extra, ['action' => $action, 'run_id' => $run->uuid]),
        ];
    }
}
