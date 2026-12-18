<?php

namespace App\Agent;

use App\Agent\EnvironmentSetup\EnvironmentSetupAgent;
use App\Agent\EnvironmentSetup\EnvironmentSitesAgent;
use App\Agent\EnvironmentSetup\SiteBuildAgent;
use App\Agent\Integrations\FeishuClient;
use App\Agent\SiteClone\SiteCloneAgent;

/**
 * 飞书建站助手菜单：统一入口，动作全部复用确定性流程，不经过 LLM。
 */
class AssistantMenu
{
    public function __construct(
        private readonly FeishuClient $client,
        private readonly EnvironmentSetupAgent $environmentSetup,
        private readonly SiteBuildAgent $siteBuild,
        private readonly EnvironmentSitesAgent $environmentSites,
        private readonly SiteCloneAgent $siteClone,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function card(): array
    {
        return [
            'config' => ['wide_screen_mode' => true],
            'header' => [
                'template' => 'blue',
                'title' => ['tag' => 'plain_text', 'content' => '建站助手菜单'],
            ],
            'elements' => [
                $this->text("按顺序使用：环境搭建 → 切换默认建站环境 → 一键建站 → 仿站 / 采集 / 导入。\n默认环境会持续保留，直到再次切换；可用「设置模板站 <站点标识>」更换默认模板站。"),
                [
                    'tag' => 'action',
                    'actions' => [
                        $this->button('测试环境搭建', 'menu_environment_test', 'primary'),
                        $this->button('正式环境搭建', 'menu_environment_production', 'default'),
                    ],
                ],
                [
                    'tag' => 'action',
                    'actions' => [
                        $this->button('切换测试环境', 'menu_site_build_environment_test', 'default'),
                        $this->button('切换正式环境', 'menu_site_build_environment_production', 'default'),
                    ],
                ],
                [
                    'tag' => 'action',
                    'actions' => [
                        $this->button('查询当前环境', 'menu_site_environment_current', 'default'),
                        $this->button('环境站点列表', 'menu_site_environment_sites', 'default'),
                    ],
                ],
                [
                    'tag' => 'action',
                    'actions' => [
                        $this->button('一键建站', 'menu_site_build', 'primary'),
                        $this->button('一键仿站', 'menu_clone', 'default'),
                    ],
                ],
                [
                    'tag' => 'action',
                    'actions' => [
                        $this->button('一键采集', 'menu_collect', 'default'),
                        $this->button('一键导入', 'menu_import', 'default'),
                    ],
                ],
                $this->text('一键建站、一键仿站已实现；一键采集与一键导入仍在规划中。仿站支持布局复刻和采样商品草稿迁移，WooCommerce 功能页保留原生短代码与表单。'),
                $this->text('营销草稿：发送「内容矩阵 站点标识 SKU 评论页链接」，也可将链接换成逐行粘贴的评论。用「任务状态 任务号」查询或「取消任务 任务号」停止。'),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>|null
     */
    public function handleAction(array $value, string $sessionId, string $chatId, string $messageId, string $userId): ?array
    {
        $action = (string) ($value['action'] ?? '');

        if (! str_starts_with($action, 'menu_')) {
            return null;
        }

        return match ($action) {
            'menu_environment_test' => $this->startEnvironment('测试环境搭建', $sessionId, $chatId, $messageId, $userId),
            'menu_environment_production' => $this->startEnvironment('正式环境搭建', $sessionId, $chatId, $messageId, $userId),
            'menu_site_build_environment_test' => $this->switchSiteBuildEnvironment('切换测试环境', $sessionId, $chatId, $messageId, $userId),
            'menu_site_build_environment_production' => $this->switchSiteBuildEnvironment('切换正式环境', $sessionId, $chatId, $messageId, $userId),
            'menu_site_environment_current' => $this->environmentSitesCommand('查询当前环境', $sessionId, $chatId, $messageId, $userId),
            'menu_site_environment_sites' => $this->environmentSitesCommand('环境站点列表', $sessionId, $chatId, $messageId, $userId),
            'menu_site_build' => $this->startSiteBuild($sessionId, $chatId, $messageId, $userId),
            'menu_clone' => $this->startSiteClone($sessionId, $chatId, $messageId, $userId),
            'menu_collect' => $this->planned('一键采集', '采集范围与目标站点', $chatId),
            'menu_import' => $this->planned('一键导入', '导入文件与字段映射', $chatId),
            default => $this->toast('info', '暂不支持该操作'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function startEnvironment(string $phrase, string $sessionId, string $chatId, string $messageId, string $userId): array
    {
        if (! $this->environmentSetup->handleText($sessionId, $phrase, $chatId, $messageId, $userId)) {
            return $this->toast('error', '当前无法启动'.$phrase.'，请稍后重试');
        }

        return $this->toast('success', '已启动'.$phrase);
    }

    /**
     * 菜单按钮与文本指令共用同一切换逻辑，确保默认环境按会话持续保存。
     *
     * @return array<string, mixed>
     */
    private function switchSiteBuildEnvironment(string $phrase, string $sessionId, string $chatId, string $messageId, string $userId): array
    {
        if (! $this->siteBuild->handleText($sessionId, $phrase, $chatId, $messageId, $userId)) {
            return $this->toast('error', '当前无法切换默认建站环境，请稍后重试');
        }

        return $this->toast('success', '默认建站环境已切换');
    }

    /**
     * 菜单按钮与环境站点管理的文本指令共用同一套逻辑。
     *
     * @return array<string, mixed>
     */
    private function environmentSitesCommand(string $phrase, string $sessionId, string $chatId, string $messageId, string $userId): array
    {
        if (! $this->environmentSites->handleText($sessionId, $phrase, $chatId, $messageId, $userId)) {
            return $this->toast('error', '当前无法处理该环境站点指令，请稍后重试');
        }

        return $this->toast('success', '已处理：'.$phrase);
    }

    /**
     * @return array<string, mixed>
     */
    private function startSiteBuild(string $sessionId, string $chatId, string $messageId, string $userId): array
    {
        $hasDefaultEnvironment = $this->siteBuild->defaultEnvironment($sessionId) !== null;

        if (! $this->siteBuild->handleText($sessionId, '一键建站', $chatId, $messageId, $userId)) {
            return $this->toast('error', '当前无法启动一键建站，请稍后重试');
        }

        if (! $hasDefaultEnvironment) {
            return $this->toast('info', '请先切换默认建站环境');
        }

        return $this->toast('success', '已启动一键建站');
    }

    /**
     * 一键仿站与文本入口共用同一套向导，按钮不绕过环境与站点前置校验。
     *
     * @return array<string, mixed>
     */
    private function startSiteClone(string $sessionId, string $chatId, string $messageId, string $userId): array
    {
        $hasDefaultEnvironment = $this->siteBuild->defaultEnvironment($sessionId) !== null;

        if (! $this->siteClone->handleText($sessionId, SiteCloneAgent::PHRASE, $chatId, $messageId, $userId)) {
            return $this->toast('error', '当前无法启动一键仿站，请稍后重试');
        }

        if (! $hasDefaultEnvironment) {
            return $this->toast('info', '请先切换默认建站环境');
        }

        return $this->toast('success', '已启动一键仿站，请按提示回复源站地址与目标站点');
    }

    /**
     * @return array<string, mixed>
     */
    private function planned(string $feature, string $requirement, string $chatId): array
    {
        $this->client->sendText($chatId, sprintf(
            '「%s」正在规划中：请先完成环境搭建与一键建站，并准备%s。功能上线后可直接输入「%s」触发。',
            $feature,
            $requirement,
            $feature,
        ));

        return $this->toast('info', $feature.'规划中，需先完成环境搭建与一键建站');
    }

    /**
     * @return array<string, mixed>
     */
    private function text(string $content): array
    {
        return ['tag' => 'div', 'text' => ['tag' => 'lark_md', 'content' => $content]];
    }

    /**
     * @return array<string, mixed>
     */
    private function button(string $text, string $action, string $type): array
    {
        return [
            'tag' => 'button',
            'text' => ['tag' => 'plain_text', 'content' => $text],
            'type' => $type,
            'value' => ['action' => $action],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toast(string $type, string $content): array
    {
        return ['toast' => ['type' => $type, 'content' => $content]];
    }
}
