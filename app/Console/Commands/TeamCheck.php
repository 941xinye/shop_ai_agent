<?php

namespace App\Console\Commands;

use App\Agent\Integrations\StoreRegistry;
use App\Agent\Team\ListingReview;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

class TeamCheck extends Command
{
    protected $signature = 'team:check {--runtime : 输出 Windows 启动参数}';

    protected $description = '只读检查内容队列配置、审批站点和 WordPress 草稿权限';

    public function handle(StoreRegistry $stores, ListingReview $reviews): int
    {
        $queue = config('team.queue');
        $dir = config('services.store.p01_dir');
        if (! preg_match('/^[a-zA-Z0-9_-]+$/D', (string) $queue) || in_array($queue, ['default', 'environment-setup', 'site-clone'], true)) {
            $this->error('TEAM_QUEUE 需要独立的队列名');

            return self::FAILURE;
        }
        if ($this->option('runtime')) {
            $this->line(json_encode(['queue' => $queue, 'dir' => $dir], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        if (config('queue.default') !== 'database' || config('queue.connections.database.queue') !== 'default') {
            $this->error('Windows 启动器要求 QUEUE_CONNECTION=database 和 DB_QUEUE=default');

            return self::FAILURE;
        }
        try {
            if (! Schema::hasColumn('team_tasks', 'supplement_of')) {
                $this->error('缺少补充评论字段，请先执行 php artisan migrate');

                return self::FAILURE;
            }
            foreach (['jobs', 'team_tasks', 'team_subtasks', 'listing_reviews', 'article_reviews', 'article_review_events'] as $table) {
                if (! Schema::hasTable($table)) {
                    $this->error("缺少表 $table，请检查迁移");

                    return self::FAILURE;
                }
            }
        } catch (Throwable) {
            $this->error('数据库连接失败，请检查数据库配置');

            return self::FAILURE;
        }

        $this->info("数据库与队列配置正常，内容队列 $queue");
        $name = config('team.wordpress.store');
        if (! $dir && ! array_filter(config('team.wordpress'))) {
            $this->warn('未启用 WordPress 草稿审批，跳过站点检查');

            return self::SUCCESS;
        }
        if (! $name || ($dir && $name !== 'p01') || count(array_filter($stores->list(), fn ($site) => $site['name'] === $name)) !== 1
            || ! ($site = $reviews->site($name)) || empty(config('team.wordpress.user')) || empty(config('team.wordpress.password'))) {
            $this->error('请检查 TEAM_WP_STORE、唯一 HTTPS 测试站、WooCommerce 密钥、审批人及 WordPress 账号');

            return self::FAILURE;
        }
        if ($dir) {
            try {
                $product = $stores->wooCommerceFor($name)->getProductBySku('TEST');
                if (empty($product['id']) || ($product['sku'] ?? '') !== 'TEST') {
                    throw new \RuntimeException;
                }
                $stores->wooCommerceFor($name)->listingForReview((string) $product['id']);
            } catch (Throwable) {
                $this->error('p01 商品读取失败，请检查本机服务、证书、密钥和 TEST 商品');

                return self::FAILURE;
            }
        }
        try {
            $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)
                ->withOptions(isset($site['ca_file']) ? ['verify' => $site['ca_file'], 'proxy' => ''] : [])
                ->withBasicAuth(config('team.wordpress.user'), config('team.wordpress.password'))
                ->get(rtrim($site['url'], '/').'/wp-json/wp/v2/users/me', ['context' => 'edit']);
            if ($response->successful() && $response->json('capabilities.edit_posts') === true) {
                $this->info('测试站绑定、审批人配置及 WordPress 草稿权限检查通过');

                return self::SUCCESS;
            }
        } catch (Throwable) {
            // Never print authenticated request details.
        }
        $this->error('WordPress 鉴权或 edit_posts 权限检查失败，请检查 HTTPS 和应用密码');

        return self::FAILURE;
    }
}
