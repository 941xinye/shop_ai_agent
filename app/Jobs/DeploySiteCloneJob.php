<?php

namespace App\Jobs;

use App\Agent\Integrations\FeishuClient;
use App\Agent\SiteClone\CloneDeployment;
use App\Agent\SiteClone\SiteCloneCardBuilder;
use App\Agent\SiteClone\SiteCloneException;
use App\Agent\SiteClone\VisualReview;
use App\Models\SiteCloneRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class DeploySiteCloneJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 2700;

    public bool $failOnTimeout = true;

    public function __construct(public string $runId)
    {
        $this->onConnection('site_clone')->onQueue('site-clone');
    }

    public function handle(CloneDeployment $deployment, VisualReview $review): void
    {
        if (SiteCloneRun::where('uuid', $this->runId)->where('status', 'deploy_queued')->update(['status' => 'deploying']) !== 1) {
            return;
        }
        $run = SiteCloneRun::where('uuid', $this->runId)->firstOrFail();
        $lock = Cache::lock('site-deploy:'.hash('sha256', strtolower($run->parameters['site_url'])), $this->timeout + 60);
        try {
            if (! $lock->get()) {
                throw new SiteCloneException('该站点已有部署任务。');
            }
            $result = $run->result;
            $result['deployment'] = $deployment->deploy($run);
            $result['message'] = '已切换主题并导入内容，商品保留为草稿。';
            $run->update(['result' => $result]);
            $result['visual'] = $review->review($run, $deployment);
            $this->finish($run, $result);
        } catch (Throwable $e) {
            $this->failed($e);
        } finally {
            $lock->release();
        }
    }

    public function failed(Throwable $e): void
    {
        $run = SiteCloneRun::where('uuid', $this->runId)->whereIn('status', ['deploying', 'deploy_queued'])->first();
        if (! $run) {
            return;
        }
        $result = $run->result;
        $result['deployment_error'] = $e instanceof SiteCloneException ? $e->getMessage() : '执行中断，请核对站点和运行环境。';
        $result['message'] = isset($result['deployment']) ? '站点已部署，视觉验收未完成。' : '部署未确认成功，素材包仍可下载。';
        $this->finish($run, $result);
    }

    private function finish(SiteCloneRun $run, array $result): void
    {
        $run->update(['status' => 'succeeded', 'result' => $result, 'finished_at' => now()]);
        try {
            app(FeishuClient::class)->sendCard($run->chat_id, app(SiteCloneCardBuilder::class)->statusCard($run));
        } catch (Throwable) {
            // Delivery failure must not repeat a site mutation.
        }
    }
}
