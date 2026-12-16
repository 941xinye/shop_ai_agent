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
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * 仿站预检：识别页面类型、生成采样计划与授权确认卡片。
 */
class PreflightSiteCloneJob implements ShouldQueue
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

    public function handle(SiteCloneCrawler $crawler, SiteCloneCardBuilder $cards): void
    {
        $run = SiteCloneRun::query()->where('uuid', $this->runId)->first();

        if ($run === null || $run->status !== 'preflighting') {
            return;
        }

        try {
            $plan = $crawler->preflight((string) $run->source_url);
        } catch (Throwable $e) {
            $this->fail($run, '预检失败：'.$e->getMessage());

            return;
        }

        $parameters = array_merge((array) ($run->parameters ?? []), [
            'source_url' => $plan['source_url'],
            'plan' => $plan['plan'],
            'home' => $plan['home'],
            'warnings' => $plan['warnings'],
            'limits' => $plan['limits'],
        ]);

        $hash = hash('sha256', (string) json_encode([
            'run' => $run->uuid,
            'source_url' => $plan['source_url'],
            'environment' => $run->environment,
            'site_id' => $run->site_id,
            'plan' => $plan['plan'],
            'limits' => $plan['limits'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $run->forceFill([
            'source_url' => $plan['source_url'],
            'parameters' => $parameters,
            'status' => 'awaiting_confirmation',
            'wizard_step' => null,
            'result' => [
                'message' => '预检完成，请确认授权后开始抓取。',
                'home' => $plan['home'],
                'warnings' => $plan['warnings'],
                'pages' => count($plan['plan']),
            ],
            'plan_hash' => $hash,
            'confirmation_expires_at' => now()->addMinutes((int) config('site_clone.confirmation_ttl_minutes', 10)),
            'last_error' => null,
        ]);

        $updated = SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->where('status', 'preflighting')
            ->update($run->getDirty());
        $run->refresh();

        if ($updated !== 1) {
            return;
        }

        $this->notify($run, $cards->planCard($run, (array) ($parameters['plan'] ?? [])));
    }

    public function failed(Throwable $e): void
    {
        $run = SiteCloneRun::query()->where('uuid', $this->runId)->first();

        if ($run === null || $run->status !== 'preflighting') {
            return;
        }

        $this->fail($run, '预检中断，请重试：'.$e->getMessage());
    }

    private function fail(SiteCloneRun $run, string $message): void
    {
        $run->forceFill([
            'status' => 'failed',
            'wizard_step' => null,
            'plan_hash' => null,
            'confirmation_expires_at' => null,
            'last_error' => mb_substr($message, 0, 1000),
            'finished_at' => now(),
        ]);

        $updated = SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->where('status', 'preflighting')
            ->update($run->getDirty());
        $run->refresh();

        if ($updated === 1) {
            $this->notify($run, app(SiteCloneCardBuilder::class)->statusCard($run));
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
            // 状态已持久化，通知失败不影响任务。
        }
    }
}
