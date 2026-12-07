<?php

namespace App\Agent\SiteClone;

use App\Models\SiteCloneRun;
use Illuminate\Support\Facades\URL;

/**
 * 一键仿站的飞书卡片：计划确认、执行状态与下载。
 */
class SiteCloneCardBuilder
{
    /**
     * @param  array<int, array<string, mixed>>  $plan
     * @return array<string, mixed>
     */
    public function planCard(SiteCloneRun $run, array $plan): array
    {
        $parameters = (array) ($run->parameters ?? []);
        $counts = [];

        foreach ($plan as $item) {
            $type = (string) ($item['type'] ?? 'unknown');
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }

        $labels = [
            'home' => '首页', 'shop' => 'Shop', 'product' => '单产品', 'category' => '分类',
            'cart' => '购物车', 'checkout' => '结账', 'account' => '我的账户', 'search' => '搜索', 'content' => '内容页',
        ];
        $summary = [];

        foreach ($counts as $type => $count) {
            $summary[] = ($labels[$type] ?? $type).' '.$count;
        }

        $lines = [
            '**源站**：'.$run->source_url,
            '**目标站点**：' . (string) ($parameters['site_name'] ?? $run->site_id) . '（'.(string) ($parameters['site_url'] ?? '').'）',
            '**目标环境**：'.($run->environment === 'production' ? '正式环境' : '测试环境'),
            '**采样计划**：'.implode('、', $summary),
            '**限额**：最多 '.(int) config('site_clone.crawl.max_pages', 20).' 页，总下载 '.(int) round(((int) config('site_clone.crawl.max_total_bytes', 100 * 1024 * 1024)) / 1048576).' MiB',
            '',
            '仿站只复刻视觉：生成 WooCommerce classic 主题 + 内容包；Shop、Cart、Checkout、My Account 保留 WooCommerce 原生短代码、表单、支付与账户逻辑，不静态化。',
            '请确认：你已获得源站的复制与素材使用授权，并同意按上述范围抓取。',
        ];

        return $this->card('一键仿站计划待确认', [
            $this->text(implode("\n", $lines)),
            [
                'tag' => 'action',
                'actions' => [
                    $this->actionButton('确认并开始抓取', 'site_clone_confirm', $run, 'primary', ['plan_hash' => (string) $run->plan_hash]),
                    $this->actionButton('取消', 'site_clone_cancel', $run, 'default'),
                ],
            ],
            $this->text('确认有效期 '.(int) config('site_clone.confirmation_ttl_minutes', 10).' 分钟，且只能使用一次。'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function statusCard(SiteCloneRun $run): array
    {
        $result = (array) ($run->result ?? []);
        $parameters = (array) ($run->parameters ?? []);
        $lines = [
            '**源站**：'.(string) ($run->source_url ?? ''),
            '**目标站点**：'.(string) ($parameters['site_name'] ?? $run->site_id),
            '**状态**：'.$this->statusLabel((string) $run->status),
        ];

        if (isset($result['message'])) {
            $lines[] = (string) $result['message'];
        }

        if ($run->last_error !== null && $run->last_error !== '') {
            $lines[] = '**原因**：'.$run->last_error;
        }

        $elements = [$this->text(implode("\n", $lines))];

        if ($run->status === 'succeeded') {
            $downloadUrl = $this->downloadUrl($run);

            if ($downloadUrl !== null) {
                $elements[] = $this->text('下载有效期至：'.($run->artifact_expires_at?->format('Y-m-d H:i') ?? '24 小时内'));
                $elements[] = [
                    'tag' => 'action',
                    'actions' => [[
                        'tag' => 'button',
                        'text' => ['tag' => 'plain_text', 'content' => '下载主题素材包'],
                        'type' => 'primary',
                        'url' => $downloadUrl,
                    ]],
                ];
            }

            if (isset($result['content']) && is_array($result['content'])) {
                $elements[] = $this->text(sprintf(
                    '内容包：内容页 %d、分类 %d、示例商品 %d。安装顺序见包内 IMPORT.txt。',
                    (int) ($result['content']['pages'] ?? 0),
                    (int) ($result['content']['categories'] ?? 0),
                    (int) ($result['content']['products'] ?? 0),
                ));
            }
        }

        if ($run->status === 'failed') {
            $elements[] = [
                'tag' => 'action',
                'actions' => [$this->actionButton('重新预检', 'site_clone_retry', $run, 'primary')],
            ];
        }

        foreach ((array) ($result['warnings'] ?? []) as $warning) {
            $elements[] = $this->text('提示：'.(string) $warning);
        }

        $template = match ($run->status) {
            'succeeded' => 'green',
            'failed' => 'red',
            'cancelled' => 'grey',
            default => 'blue',
        };

        return $this->card('一键仿站', $elements, $template);
    }

    public function downloadUrl(SiteCloneRun $run): ?string
    {
        if ($run->status !== 'succeeded' || $run->artifact_path === null) {
            return null;
        }

        if ($run->artifact_expires_at !== null && $run->artifact_expires_at->isPast()) {
            return null;
        }

        $url = URL::temporarySignedRoute(
            'site-clone.download',
            $run->artifact_expires_at ?? now()->addHours((int) config('site_clone.artifact_ttl_hours', 24)),
            ['run' => $run->uuid],
        );

        return preg_replace('/^http:\/\//i', 'https://', $url) ?? $url;
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'collecting' => '收集中',
            'preflighting' => '正在预检页面与样式',
            'awaiting_confirmation' => '等待授权确认',
            'queued' => '已确认，等待抓取',
            'crawling' => '正在抓取',
            'packaging' => '正在生成主题素材',
            'succeeded' => '已完成',
            'failed' => '失败',
            'cancelled' => '已取消',
            default => $status,
        };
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
    private function actionButton(string $text, string $action, SiteCloneRun $run, string $type, array $extra = []): array
    {
        return [
            'tag' => 'button',
            'text' => ['tag' => 'plain_text', 'content' => $text],
            'type' => $type,
            'value' => array_merge($extra, ['action' => $action, 'run_id' => $run->uuid]),
        ];
    }
}
