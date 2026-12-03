<?php

namespace App\Agent\EnvironmentSetup;

use App\Agent\Integrations\FeishuClient;
use App\Jobs\VerifySiteBuildJob;
use App\Models\EnvironmentSetupRun;
use App\Models\SiteBuildRun;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * 一键建站入口：与环境搭建完全分开，先校验环境就绪，再进入建站步骤。
 */
class SiteBuildAgent
{
    public function __construct(
        private readonly FeishuClient $client,
        private readonly SiteBuildCardBuilder $cards,
        private readonly TestStoreSiteSetup $siteSetup,
    ) {}

    public function handleText(string $sessionId, string $text, string $chatId, string $messageId, string $userId): bool
    {
        $switchedEnvironment = match ($text) {
            '切换测试环境' => 'test',
            '切换正式环境' => 'production',
            default => null,
        };

        if ($switchedEnvironment !== null) {
            // 默认环境按会话永久缓存，只有显式切换才覆盖，不随单次建站任务结束而清除。
            Cache::forever($this->environmentCacheKey($sessionId), $switchedEnvironment);
            $this->cancelCollecting($sessionId);

            $label = $switchedEnvironment === 'test' ? '测试环境' : '正式环境';
            $this->client->replyText($messageId, "已切换默认建站环境：{$label}。后续一键建站将持续使用该环境，直到下次切换。");

            return true;
        }

        if ($text === '一键建站') {
            $environment = $this->defaultEnvironment($sessionId);

            if ($environment === null) {
                $this->client->replyText($messageId, '请先单独切换默认建站环境：输入「切换测试环境」或「切换正式环境」。切换后会持续生效，再输入「一键建站」即可创建新站点。');

                return true;
            }

            $this->cancelCollecting($sessionId);
            $this->cancelCollectingEnvironmentSetups($sessionId);

            $run = SiteBuildRun::create([
                'uuid' => (string) Str::uuid(),
                'session_id' => $sessionId,
                'user_id' => $userId,
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'environment' => $environment,
                'status' => 'verifying',
                'wizard_step' => null,
                'parameters' => [],
            ]);

            VerifySiteBuildJob::dispatch($run->uuid);
            $this->client->replyCard($messageId, $this->cards->statusCard($run));

            return true;
        }

        $active = SiteBuildRun::query()
            ->where('session_id', $sessionId)
            ->where('status', 'collecting')
            ->latest('id')
            ->first();

        if ($active === null) {
            return false;
        }

        if ($text === '/reset' || $text === '取消建站') {
            $this->close($active);

            if ($text === '/reset') {
                return false;
            }

            $this->client->replyText($messageId, '已取消一键建站。');

            return true;
        }

        if ($active->updated_at !== null && $active->updated_at->copy()->addMinutes(30)->isPast()) {
            $this->close($active);

            return false;
        }

        $this->siteSetup->continue($active, $text, $messageId);

        return true;
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>|null
     */
    public function handleAction(array $value, string $userId): ?array
    {
        $action = (string) ($value['action'] ?? '');

        if (! str_starts_with($action, 'site_build_')) {
            return null;
        }

        $run = SiteBuildRun::query()->where('uuid', (string) ($value['run_id'] ?? ''))->first();

        if ($run === null) {
            return $this->toast('error', '建站任务不存在');
        }

        if (! hash_equals($run->user_id, $userId)) {
            return $this->toast('error', '只有任务发起人才能操作');
        }

        return match ($action) {
            'site_build_cancel' => $this->cancel($run),
            'site_build_retry' => $this->retry($run),
            default => $this->toast('info', '暂不支持该操作'),
        };
    }

    /**
     * 读取当前会话持续使用的建站环境；无选择或缓存值异常时要求重新切换。
     */
    public function defaultEnvironment(string $sessionId): ?string
    {
        $environment = Cache::get($this->environmentCacheKey($sessionId));

        return in_array($environment, ['test', 'production'], true) ? $environment : null;
    }

    private function environmentCacheKey(string $sessionId): string
    {
        return 'site_build_default_environment:'.$sessionId;
    }

    /**
     * @return array<string, mixed>
     */
    private function cancel(SiteBuildRun $run): array
    {
        if (in_array($run->status, ['succeeded', 'cancelled'], true)) {
            return $this->toast('info', '任务已结束');
        }

        if ($run->status === 'provisioning') {
            return $this->toast('info', '站点正在创建，请等待完成');
        }

        $this->close($run);

        return $this->toast('success', '已取消一键建站');
    }

    /**
     * @return array<string, mixed>
     */
    private function retry(SiteBuildRun $run): array
    {
        if ($run->status !== 'failed') {
            return $this->toast('info', '只有失败任务可以重试');
        }

        $run->forceFill([
            'status' => 'verifying',
            'wizard_step' => null,
            'result' => null,
            'last_error' => null,
            'finished_at' => null,
        ])->save();
        VerifySiteBuildJob::dispatch($run->uuid);

        return $this->toast('success', '正在重新校验环境');
    }

    private function close(SiteBuildRun $run): void
    {
        $run->forceFill(['status' => 'cancelled', 'wizard_step' => null, 'finished_at' => now()])->save();
    }

    private function cancelCollecting(string $sessionId): void
    {
        SiteBuildRun::query()
            ->where('session_id', $sessionId)
            ->whereIn('status', ['collecting', 'verifying'])
            ->update(['status' => 'cancelled', 'wizard_step' => null, 'finished_at' => now()]);
    }

    /**
     * 建站向导优先时，同一会话里未完成的环境搭建向导不再拦截后续消息。
     */
    private function cancelCollectingEnvironmentSetups(string $sessionId): void
    {
        EnvironmentSetupRun::query()
            ->where('session_id', $sessionId)
            ->where('status', 'collecting')
            ->update([
                'status' => 'cancelled',
                'wizard_step' => null,
                'confirmation_token_hash' => null,
                'confirmation_expires_at' => null,
                'finished_at' => now(),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function toast(string $type, string $content): array
    {
        return ['toast' => ['type' => $type, 'content' => $content]];
    }
}
