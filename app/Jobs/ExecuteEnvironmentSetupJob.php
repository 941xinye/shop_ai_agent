<?php

namespace App\Jobs;

use App\Agent\EnvironmentSetup\EnvironmentCredentialVault;
use App\Agent\EnvironmentSetup\EnvironmentSetupCardBuilder;
use App\Agent\EnvironmentSetup\EnvironmentSetupExecutor;
use App\Agent\Integrations\FeishuClient;
use App\Models\EnvironmentSetupRun;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class ExecuteEnvironmentSetupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public int $timeout = 7200;

    public function __construct(public string $runId)
    {
        $this->onConnection('environment')->onQueue('environment-setup');
    }

    public function handle(
        EnvironmentSetupExecutor $executor,
        EnvironmentCredentialVault $vault,
        FeishuClient $client,
        EnvironmentSetupCardBuilder $cards,
    ): void {
        $run = DB::transaction(function (): ?EnvironmentSetupRun {
            $locked = EnvironmentSetupRun::query()->where('uuid', $this->runId)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== 'queued') {
                return null;
            }

            $locked->forceFill(['status' => 'running', 'started_at' => now(), 'last_error' => null])->save();

            return $locked->fresh();
        });

        if ($run === null) {
            return;
        }
        $this->notify($client, $run, $cards->statusCard($run->fresh()));
        $credentials = null;

        try {
            if ($run->environment === 'production') {
                $credentials = $vault->consume($run);

                if ($credentials === null) {
                    throw new \RuntimeException('部署凭证不存在或已过期，请重试并重新提交');
                }
            }

            $result = $executor->execute($run->fresh(), $credentials);
            $run->forceFill([
                'status' => 'succeeded',
                'result' => $result,
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            $run->forceFill([
                'status' => 'failed',
                'last_error' => mb_substr($this->redact($e->getMessage(), $credentials ?? []), 0, 1000),
                'finished_at' => now(),
            ])->save();
        } finally {
            $vault->purge($run);
        }

        $finished = $run->fresh();
        $this->notify($client, $finished, $cards->statusCard($finished));
    }

    public function failed(Throwable $e): void
    {
        $run = DB::transaction(function (): ?EnvironmentSetupRun {
            $locked = EnvironmentSetupRun::query()->where('uuid', $this->runId)->lockForUpdate()->first();

            if ($locked === null || ! in_array($locked->status, ['queued', 'running'], true)) {
                return null;
            }

            $locked->forceFill([
                'status' => 'failed',
                'last_error' => '环境执行中断，请重试；正式环境需重新提交凭证。',
                'finished_at' => now(),
            ])->save();
            app(EnvironmentCredentialVault::class)->purge($locked);

            return $locked->fresh();
        });

        if ($run !== null) {
            $this->notify(app(FeishuClient::class), $run, app(EnvironmentSetupCardBuilder::class)->statusCard($run));
        }
    }

    /**
     * @param  array<string, string>  $credentials
     */
    private function redact(string $text, array $credentials): string
    {
        foreach ($credentials as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '[REDACTED]', $text);
            }
        }

        return preg_replace('/-----BEGIN [^-]+-----.*?-----END [^-]+-----/s', '[REDACTED]', $text) ?? $text;
    }

    /**
     * @param  array<string, mixed>  $card
     */
    private function notify(FeishuClient $client, EnvironmentSetupRun $run, array $card): void
    {
        try {
            $client->sendCard($run->chat_id, $card);
        } catch (Throwable) {
            // 执行结果以数据库为准，飞书通知失败可重试，不回滚服务器结果。
        }
    }
}
