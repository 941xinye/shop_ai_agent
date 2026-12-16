<?php

namespace App\Jobs;

use App\Agent\EnvironmentSetup\EnvironmentAdapterRegistry;
use App\Agent\EnvironmentSetup\EnvironmentSetupCardBuilder;
use App\Agent\Integrations\FeishuClient;
use App\Models\EnvironmentSetupRun;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class InspectEnvironmentSetupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 300;

    public function __construct(public string $runId)
    {
        $this->onConnection('environment')->onQueue('environment-setup');
    }

    public function handle(
        EnvironmentAdapterRegistry $adapters,
        FeishuClient $client,
        EnvironmentSetupCardBuilder $cards,
    ): void {
        $run = EnvironmentSetupRun::query()->where('uuid', $this->runId)->first();

        if ($run === null || $run->status !== 'inspecting') {
            return;
        }

        try {
            $adapter = $adapters->for($run->platform);
            $inspection = $adapter->inspect($run);
            $token = null;

            $run = $this->transition($run, function (EnvironmentSetupRun $locked) use ($inspection, $adapter, &$token): void {
                if ($inspection['state'] === 'healthy') {
                    $locked->forceFill([
                        'status' => 'succeeded',
                        'result' => $inspection['details'],
                        'finished_at' => now(),
                    ])->save();
                } elseif ($inspection['state'] === 'missing') {
                    $locked->storePlan($adapter->plan($locked));
                    $token = Str::random(64);
                    $locked->prepareConfirmation($token, now()->addMinutes(5));
                } elseif ($inspection['state'] === 'repair') {
                    $locked->forceFill([
                        'status' => 'failed',
                        'last_error' => (string) ($inspection['details']['message'] ?? '请先修复现有环境'),
                        'result' => $inspection['details'],
                        'finished_at' => now(),
                    ])->save();
                } else {
                    throw new \RuntimeException('环境检测返回了未知状态');
                }
            });

            if ($run === null) {
                return;
            }

            if ($run->status === 'awaiting_confirmation') {
                $this->notify($client, $run, $cards->confirmationCard($run, (string) $token));
            } else {
                $this->notify($client, $run, $cards->statusCard($run));
            }
        } catch (Throwable $e) {
            $run = $this->transition($run, function (EnvironmentSetupRun $locked) use ($e): void {
                $locked->forceFill([
                    'status' => 'failed',
                    'last_error' => mb_substr($e->getMessage(), 0, 1000),
                    'finished_at' => now(),
                ])->save();
            });

            if ($run !== null) {
                $this->notify($client, $run, $cards->statusCard($run));
            }
        }
    }

    public function failed(Throwable $e): void
    {
        $run = DB::transaction(function (): ?EnvironmentSetupRun {
            $locked = EnvironmentSetupRun::query()->where('uuid', $this->runId)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== 'inspecting') {
                return null;
            }

            $locked->forceFill([
                'status' => 'failed',
                'last_error' => '环境检测中断，请使用重试按钮重新检测。',
                'finished_at' => now(),
            ])->save();

            return $locked->fresh();
        });

        if ($run !== null) {
            $this->notify(app(FeishuClient::class), $run, app(EnvironmentSetupCardBuilder::class)->statusCard($run));
        }
    }

    private function transition(EnvironmentSetupRun $run, Closure $update): ?EnvironmentSetupRun
    {
        return DB::transaction(function () use ($run, $update): ?EnvironmentSetupRun {
            $locked = EnvironmentSetupRun::query()->lockForUpdate()->find($run->getKey());

            if ($locked === null || $locked->status !== 'inspecting') {
                return null;
            }

            $update($locked);

            return $locked->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $card
     */
    private function notify(FeishuClient $client, EnvironmentSetupRun $run, array $card): void
    {
        try {
            $client->sendCard($run->chat_id, $card);
        } catch (Throwable) {
            // 状态已持久化，通知失败不能把已完成的检测结果改成搭建失败。
        }
    }
}
