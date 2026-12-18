<?php

namespace App\Jobs;

use App\Agent\Integrations\FeishuClient;
use App\Agent\SiteClone\DesignTokenExtractor;
use App\Agent\SiteClone\SiteCloneCardBuilder;
use App\Agent\SiteClone\WordPressPackageBuilder;
use App\Models\SiteCloneRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * 生成主题、WXR 与报告，输出私有、限时下载的总 ZIP。
 */
class PackageSiteCloneJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 300;

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->runId))->dontRelease()->expireAfter($this->timeout + 60)];
    }

    public function __construct(public string $runId)
    {
        $this->onConnection('site_clone')->onQueue('site-clone');
    }

    public function handle(DesignTokenExtractor $tokens, WordPressPackageBuilder $packages, SiteCloneCardBuilder $cards): void
    {
        $run = SiteCloneRun::query()->where('uuid', $this->runId)->first();

        if ($run === null || $run->status !== 'packaging') {
            return;
        }

        $parameters = (array) ($run->parameters ?? []);
        $crawl = (array) ($parameters['crawl'] ?? []);
        $plan = (array) ($parameters['plan'] ?? []);
        $workDir = Storage::disk('local')->path(
            trim((string) config('site_clone.storage_path', 'site-clone'), '/').'/'.$run->uuid.'/work',
        );

        try {
            $designTokens = $tokens->extract($this->readCss($crawl, $workDir), $this->inlineCss($crawl, $workDir));
            $package = $packages->build($run, $workDir, $crawl, $designTokens, $plan);
        } catch (Throwable $e) {
            $this->fail($run, '打包失败：'.$e->getMessage(), $cards);

            return;
        }

        $expiresAt = now()->addHours((int) config('site_clone.artifact_ttl_hours', 24));
        $run->forceFill([
            'status' => 'succeeded',
            'result' => [
                'message' => '仿站主题素材包已生成。',
                'sha256' => $package['sha256'],
                'deploy_token' => bin2hex(random_bytes(24)),
                'size' => $package['size'],
                'content' => $package['content'],
                'theme' => [
                    'slug' => $package['theme']['slug'],
                    'version' => $package['theme']['version'],
                    'woocommerce_baseline' => $package['theme']['woocommerce_baseline'],
                ],
                'warnings' => $package['manifest']['warnings'] ?? [],
            ],
            'artifact_path' => $package['artifact_path'],
            'artifact_expires_at' => $expiresAt,
            'last_error' => null,
            'finished_at' => now(),
        ]);

        $updated = SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->where('status', 'packaging')
            ->update($run->getDirty());
        $run->refresh();

        if ($updated !== 1) {
            return;
        }

        $this->notify($run, $cards->statusCard($run));
    }

    public function failed(Throwable $e): void
    {
        $run = SiteCloneRun::query()->where('uuid', $this->runId)->first();

        if ($run === null || $run->status !== 'packaging') {
            return;
        }

        $this->fail($run, '打包中断：'.$e->getMessage(), app(SiteCloneCardBuilder::class));
    }

    /**
     * @param  array<string, mixed>  $crawl
     * @return array<int, string>
     */
    private function readCss(array $crawl, string $workDir): array
    {
        $chunks = [];

        foreach ((array) ($crawl['css'] ?? []) as $css) {
            $file = (string) ($css['file'] ?? '');

            if ($file === '') {
                continue;
            }

            $absolute = rtrim($workDir, '/\\').'/'.$file;

            if (is_file($absolute)) {
                $chunks[] = (string) file_get_contents($absolute);
            }
        }

        return $chunks;
    }

    /**
     * @param  array<string, mixed>  $crawl
     */
    private function inlineCss(array $crawl, string $workDir): string
    {
        $inline = [];

        foreach ((array) ($crawl['pages'] ?? []) as $page) {
            $file = (string) ($page['file'] ?? '');

            if ($file === '') {
                continue;
            }

            $absolute = rtrim($workDir, '/\\').'/'.$file;

            if (! is_file($absolute)) {
                continue;
            }

            $html = (string) file_get_contents($absolute);

            if (preg_match_all('/<style\b[^>]*>(.*?)<\/style>/is', $html, $matches) > 0) {
                foreach ((array) ($matches[1] ?? []) as $chunk) {
                    $inline[] = (string) $chunk;
                }
            }
        }

        return implode("\n", $inline);
    }

    private function fail(SiteCloneRun $run, string $message, SiteCloneCardBuilder $cards): void
    {
        $run->forceFill([
            'status' => 'failed',
            'last_error' => mb_substr($message, 0, 1000),
            'finished_at' => now(),
        ]);

        $updated = SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->where('status', 'packaging')
            ->update($run->getDirty());
        $run->refresh();

        if ($updated === 1) {
            $this->notify($run, $cards->statusCard($run));
        }
    }

    /**
     * @param  array<string, mixed>  $card
     */
    private function notify(SiteCloneRun $run, array $card): void
    {
        try {
            app(FeishuClient::class)->sendCard($run->chat_id, $card);
        } catch (Throwable) {
            // 状态与产物已持久化，通知失败不回滚。
        }
    }
}
