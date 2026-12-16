<?php

namespace App\Jobs;

use App\Agent\Integrations\FeishuClient;
use App\Agent\SiteClone\SiteCloneCardBuilder;
use App\Agent\SiteClone\SiteCloneCrawler;
use App\Models\SiteCloneRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * 按已确认的采样计划抓取页面、样式与图片。
 */
class CrawlSiteCloneJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 1800;

    public function __construct(public string $runId)
    {
        $this->onConnection('site_clone')->onQueue('site-clone');
    }

    public function handle(SiteCloneCrawler $crawler): void
    {
        $run = SiteCloneRun::query()->where('uuid', $this->runId)->first();

        if ($run === null) {
            return;
        }

        $claimed = SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->where('status', 'queued')
            ->update(['status' => 'crawling', 'updated_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $run->refresh();
        $parameters = (array) ($run->parameters ?? []);
        $plan = (array) ($parameters['plan'] ?? []);

        if ($plan === []) {
            $this->fail($run, '缺少采样计划，请重新预检。');

            return;
        }

        $workDir = Storage::disk('local')->path(
            trim((string) config('site_clone.storage_path', 'site-clone'), '/').'/'.$run->uuid.'/work',
        );

        try {
            $crawl = $crawler->crawl($plan, $workDir, (string) $run->source_url);
        } catch (Throwable $e) {
            $this->fail($run, '抓取失败：'.$e->getMessage());

            return;
        }

        if ((array) ($crawl['pages'] ?? []) === []) {
            $this->fail($run, '没有抓取到可用页面，请检查源站可访问性、robots.txt 与限额配置。');

            return;
        }

        $parameters['crawl'] = [
            'pages' => $crawl['pages'],
            'css' => $crawl['css'],
            'images' => $crawl['images'],
            'warnings' => $crawl['warnings'],
            'bytes' => $crawl['bytes'],
        ];

        $run->forceFill([
            'parameters' => $parameters,
            'status' => 'packaging',
            'result' => [
                'message' => '抓取完成，正在生成主题与内容包。',
                'pages' => count((array) $crawl['pages']),
                'bytes' => $crawl['bytes'],
                'warnings' => $crawl['warnings'],
            ],
            'last_error' => null,
        ]);

        $updated = SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->where('status', 'crawling')
            ->update($run->getDirty());
        $run->refresh();

        if ($updated !== 1) {
            return;
        }

        PackageSiteCloneJob::dispatch($run->uuid);
    }

    public function failed(Throwable $e): void
    {
        $run = SiteCloneRun::query()->where('uuid', $this->runId)->first();

        if ($run === null || ! in_array($run->status, ['queued', 'crawling'], true)) {
            return;
        }

        $this->fail($run, '抓取中断：'.$e->getMessage());
    }

    private function fail(SiteCloneRun $run, string $message): void
    {
        $run->forceFill([
            'status' => 'failed',
            'last_error' => mb_substr($message, 0, 1000),
            'finished_at' => now(),
        ]);

        $updated = SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->whereIn('status', ['queued', 'crawling', 'packaging'])
            ->update($run->getDirty());
        $run->refresh();

        if ($updated === 1) {
            $this->notify($run);
        }
    }

    private function notify(SiteCloneRun $run): void
    {
        try {
            app(FeishuClient::class)->sendCard($run->chat_id, app(SiteCloneCardBuilder::class)->statusCard($run));
        } catch (Throwable) {
            // 状态已持久化。
        }
    }
}
