<?php

namespace App\Jobs;

use App\Agent\EnvironmentSetup\EnvironmentSiteCatalog;
use App\Agent\EnvironmentSetup\SiteProductInspector;
use App\Agent\EnvironmentSetup\SiteServerRemover;
use App\Agent\Integrations\FeishuClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/**
 * 队列执行测试环境站点删除：复查产品数据、删除服务器站点、移除生成配置并回发结果。
 *
 * 删除动作不放在飞书回调线程，避免 Webhook 超时或长连接 worker 被阻塞。
 */
class DeleteEnvironmentSiteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 300;

    /**
     * @param  array<int, string>  $names  同地址的生成站点名称集合
     */
    public function __construct(
        public string $chatId,
        public array $names,
        public string $url,
        public string $domain,
        public string $rawUrl,
    ) {
        $this->onConnection('environment')->onQueue('environment-setup');
    }

    public function handle(
        FeishuClient $client,
        EnvironmentSiteCatalog $catalog,
        SiteProductInspector $inspector,
        SiteServerRemover $remover,
    ): void {
        $matches = $catalog->findByUrl('test', $this->url);
        $currentNames = array_values(array_unique(array_column(
            array_filter($matches, static fn (array $site): bool => $site['source'] === 'generated'),
            'name',
        )));

        $expectedNames = array_values(array_unique($this->names));
        sort($expectedNames);
        sort($currentNames);

        if ($matches === [] || $expectedNames !== $currentNames) {
            $client->sendText($this->chatId, '站点配置已变化，已取消删除：'.$this->rawUrl.'。');

            return;
        }

        $hasProducts = $inspector->hasProducts($matches[0]);

        if ($hasProducts === true) {
            $client->sendText($this->chatId, '站点 '.$this->rawUrl.' 仍有产品数据，已取消删除，站点配置未改动。');

            return;
        }

        if ($hasProducts === null) {
            $client->sendText($this->chatId, '无法再次确认站点 '.$this->rawUrl.' 无产品数据，已取消删除，站点配置未改动。');

            return;
        }

        try {
            $remover->remove($this->domain);
        } catch (Throwable $e) {
            $reason = $e instanceof RuntimeException ? $e->getMessage() : '服务器站点删除失败';
            $client->sendText($this->chatId, '删除站点 '.$this->rawUrl.' 失败：'.mb_substr($reason, 0, 500).'。站点配置未改动。');

            return;
        }

        $removed = 0;

        foreach ($this->names as $name) {
            if ($catalog->removeGenerated($name)) {
                $removed++;
            }
        }

        $message = sprintf('已删除站点 %s（服务器站点已移除，已移除 %d 个生成配置）。', $this->rawUrl, $removed);

        if ($removed !== count($this->names)) {
            $message .= ' 部分站点配置未能移除，请人工检查。';
        }

        $staticSites = array_values(array_filter(
            $catalog->staticTestSites(),
            fn (array $site): bool => rtrim(mb_strtolower(trim($site['url'])), '/') === rtrim(mb_strtolower(trim($this->url)), '/'),
        ));

        if ($staticSites !== []) {
            $staticNames = implode('、', array_map(static fn (array $site): string => (string) $site['name'], $staticSites));
            $message .= ' 静态配置 '.$staticNames.' 仍引用该地址，请人工移除。';
        }

        $client->sendText($this->chatId, $message);
    }
}
