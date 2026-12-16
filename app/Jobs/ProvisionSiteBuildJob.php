<?php

namespace App\Jobs;

use App\Agent\EnvironmentSetup\TestStoreSiteSetup;
use App\Agent\Integrations\FeishuClient;
use App\Models\SiteBuildRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * 队列执行测试环境站点创建：调用服务器创建器、写入站点配置并回发结果。
 *
 * 创建站点包含复制文件、导入数据库与重载 Nginx，耗时远超飞书回调时限，
 * 因此不在 Webhook 线程执行；只消费仍处于 provisioning 的建站任务。
 */
class ProvisionSiteBuildJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 900;

    public function __construct(public string $runId)
    {
        $this->onConnection('environment')->onQueue('environment-setup');
    }

    public function handle(TestStoreSiteSetup $setup): void
    {
        $run = SiteBuildRun::query()->where('uuid', $this->runId)->first();

        if ($run === null || $run->status !== 'provisioning') {
            return;
        }

        $setup->provision($run);
    }

    /**
     * 队列中断时兜底失败状态，避免任务永久停留在 provisioning。
     */
    public function failed(Throwable $e): void
    {
        $run = SiteBuildRun::query()->where('uuid', $this->runId)->first();

        if ($run === null || $run->status !== 'provisioning') {
            return;
        }

        $run->forceFill([
            'status' => 'failed',
            'wizard_step' => null,
            'last_error' => mb_substr('站点创建中断：'.$e->getMessage(), 0, 1000),
            'finished_at' => now(),
        ])->save();

        try {
            app(FeishuClient::class)->sendText($run->chat_id, '站点创建中断，请重新发起一键建站。');
        } catch (Throwable) {
            // 状态已持久化，通知失败不回滚建站状态。
        }
    }
}
