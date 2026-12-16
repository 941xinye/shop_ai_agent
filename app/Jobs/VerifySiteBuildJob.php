<?php

namespace App\Jobs;

use App\Agent\EnvironmentSetup\HyperVBtAdapter;
use App\Agent\EnvironmentSetup\SiteBuildCardBuilder;
use App\Agent\EnvironmentSetup\TestStoreSiteSetup;
use App\Agent\Integrations\FeishuClient;
use App\Models\EnvironmentSetupRun;
use App\Models\SiteBuildRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * 一键建站前的环境就绪校验：环境未就绪时只提示先搭建环境，不执行建站。
 */
class VerifySiteBuildJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 300;

    public function __construct(public string $runId)
    {
        $this->onConnection('environment')->onQueue('environment-setup');
    }

    public function handle(SiteBuildCardBuilder $cards, TestStoreSiteSetup $siteSetup): void
    {
        $run = SiteBuildRun::query()->where('uuid', $this->runId)->first();

        if ($run === null || $run->status !== 'verifying') {
            return;
        }

        if ($run->environment === 'production') {
            $this->verifyProduction($run, $cards);

            return;
        }

        try {
            $inspection = app(HyperVBtAdapter::class)->inspectCurrent();
        } catch (Throwable $e) {
            $this->fail($run, $cards, '无法连接测试环境：'.$e->getMessage());

            return;
        }

        if (($inspection['state'] ?? '') !== 'healthy') {
            $reason = (string) ($inspection['details']['message'] ?? '环境未就绪');
            $this->fail($run, $cards, '请先完成测试环境搭建并确保健康：'.$reason);

            return;
        }

        if (! $this->transition($run, ['verifying'], [
            'status' => 'collecting',
            'wizard_step' => null,
            'result' => $inspection['details'],
        ])) {
            return;
        }

        // 无论是否已有同地址站点，都必须继续收集新站点信息，不能在此处提前完成。
        $siteSetup->announce($run);
    }

    public function failed(Throwable $e): void
    {
        $run = SiteBuildRun::query()->where('uuid', $this->runId)->first();

        if ($run === null || in_array($run->status, ['succeeded', 'cancelled'], true)) {
            return;
        }

        $this->fail($run, app(SiteBuildCardBuilder::class), '环境校验中断，请重试。');
    }

    private function verifyProduction(SiteBuildRun $run, SiteBuildCardBuilder $cards): void
    {
        $setup = EnvironmentSetupRun::query()
            ->where('session_id', $run->session_id)
            ->where('environment', 'production')
            ->where('status', 'succeeded')
            ->latest('id')
            ->first();

        if ($setup === null) {
            $this->fail($run, $cards, '请先完成正式环境搭建，成功后才能一键建站。');

            return;
        }

        $parameters = $setup->parameters ?? [];
        $domain = (string) ($parameters['domain'] ?? '');

        if (! $this->transition($run, ['verifying'], [
            'status' => 'succeeded',
            'finished_at' => now(),
            'result' => [
                'message' => '正式环境已就绪。正式环境站点配置需手动添加。',
                'config' => [
                    'url' => $domain === '' ? '' : 'https://'.$domain.'/',
                    'ipaddr' => (string) ($parameters['host'] ?? ''),
                ],
            ],
        ])) {
            return;
        }

        $this->notify($run, $cards);
    }

    private function fail(SiteBuildRun $run, SiteBuildCardBuilder $cards, string $message): void
    {
        if (! $this->transition($run, ['verifying', 'collecting'], [
            'status' => 'failed',
            'wizard_step' => null,
            'last_error' => mb_substr($message, 0, 1000),
            'finished_at' => now(),
        ])) {
            return;
        }

        $this->notify($run, $cards);
    }

    /**
     * 只允许处于指定前置状态的任务消费结果，防止切换环境后旧任务覆盖 cancelled 状态。
     * 先经模型 forceFill 完成 JSON 与时间字段转换，再用状态条件执行原子更新。
     *
     * @param  array<int, string>  $fromStatuses
     * @param  array<string, mixed>  $attributes
     */
    private function transition(SiteBuildRun $run, array $fromStatuses, array $attributes): bool
    {
        $run->forceFill($attributes);
        $updated = SiteBuildRun::query()
            ->whereKey($run->getKey())
            ->whereIn('status', $fromStatuses)
            ->update($run->getDirty());
        $run->refresh();

        return $updated === 1;
    }

    private function notify(SiteBuildRun $run, SiteBuildCardBuilder $cards): void
    {
        try {
            app(FeishuClient::class)->sendCard($run->chat_id, $cards->statusCard($run));
        } catch (Throwable) {
            // 状态已持久化，通知失败不能回滚建站状态。
        }
    }
}
