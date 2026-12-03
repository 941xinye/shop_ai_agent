<?php

namespace App\Agent\EnvironmentSetup;

use App\Models\EnvironmentSetupRun;

class EnvironmentSetupCardBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function platformCard(EnvironmentSetupRun $run): array
    {
        return $this->card('正式环境搭建', [
            $this->text('请选择目标平台。后续将分步收集域名和主机；密码、私钥只通过一次性安全表单提交。'),
            [
                'tag' => 'action',
                'actions' => [
                    $this->button('宝塔 Linux', 'environment_select', $run, 'primary', ['platform' => 'bt']),
                    $this->button('cPanel', 'environment_select', $run, 'default', ['platform' => 'cpanel']),
                    $this->button('Windows Server', 'environment_select', $run, 'default', ['platform' => 'windows']),
                    $this->button('取消', 'environment_cancel', $run, 'default'),
                ],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function credentialCard(EnvironmentSetupRun $run, string $url): array
    {
        return $this->card('安全提交凭证', [
            $this->text("平台：{$run->platform}\n请在 10 分钟内打开[一次性安全表单]({$url})提交。表单成功提交后链接立即失效。"),
            $this->text('请勿在飞书聊天中发送密码、私钥或主机密钥。'),
            ['tag' => 'action', 'actions' => [$this->button('取消', 'environment_cancel', $run, 'default')]],
        ], 'orange');
    }

    /**
     * @return array<string, mixed>
     */
    public function confirmationCard(EnvironmentSetupRun $run, string $token): array
    {
        $parameters = $run->parameters ?? [];
        $plan = $run->plan ?? [];
        $steps = array_map(fn (array $step): string => '• '.(string) $step['name'], $plan['steps'] ?? []);

        $title = $run->environment === 'test' ? '确认测试环境执行计划' : '确认正式环境执行计划';

        return $this->card($title, [
            $this->text(sprintf(
                "平台：%s\n域名：%s\n主机：%s\n端口：%s\n部署用户：%s",
                $run->platform,
                $parameters['domain'] ?? '-',
                $parameters['host'] ?? '-',
                $parameters['port'] ?? '-',
                $parameters['username'] ?? '-',
            )),
            $this->text(implode("\n", $steps)),
            $this->text('计划 SHA-256：`'.$run->plan_hash.'`。仅执行上述固定模板，不包含任何凭证。'),
            [
                'tag' => 'action',
                'actions' => [
                    $this->button('确认执行', 'environment_confirm', $run, 'danger', [
                        'token' => $token,
                        'plan_hash' => $run->plan_hash,
                    ]),
                    $this->button('取消', 'environment_cancel', $run, 'default'),
                ],
            ],
        ], 'orange');
    }

    /**
     * @return array<string, mixed>
     */
    public function statusCard(EnvironmentSetupRun $run): array
    {
        $result = $run->result ?? [];
        $lines = [(string) ($result['message'] ?? $run->last_error ?? '环境搭建状态已更新')];

        foreach (['public_url' => '访问地址', 'panel_url' => '面板地址'] as $key => $label) {
            if (($result[$key] ?? '') !== '') {
                $lines[] = $label.'：'.$result[$key];
            }
        }

        $elements = [$this->text(implode("\n", $lines))];

        if ($run->status === 'failed') {
            $elements[] = [
                'tag' => 'action',
                'actions' => [$this->button('重试', 'environment_retry', $run, 'primary')],
            ];
        }

        $title = match ($run->status) {
            'running' => '环境搭建执行中',
            'succeeded' => $run->environment === 'test' ? '测试环境已就绪' : '正式环境已就绪',
            'failed' => '环境搭建需要处理',
            default => '环境搭建进度',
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
    private function button(string $text, string $action, EnvironmentSetupRun $run, string $type, array $extra = []): array
    {
        return [
            'tag' => 'button',
            'text' => ['tag' => 'plain_text', 'content' => $text],
            'type' => $type,
            'value' => array_merge($extra, ['action' => $action, 'run_id' => $run->uuid]),
        ];
    }
}
