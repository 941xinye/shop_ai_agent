<?php

namespace App\Agent\EnvironmentSetup;

use App\Agent\Integrations\FeishuClient;
use App\Jobs\ExecuteEnvironmentSetupJob;
use App\Jobs\InspectEnvironmentSetupJob;
use App\Models\EnvironmentSetupRun;
use App\Models\SiteBuildRun;
use App\Models\SiteCloneRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * 环境搭建使用固定状态机，不把固定命令或执行参数交给 LLM 判断。
 */
class EnvironmentSetupAgent
{
    public function __construct(
        private readonly FeishuClient $client,
        private readonly EnvironmentSetupCardBuilder $cards,
        private readonly EnvironmentCredentialVault $credentials,
        private readonly EnvironmentPlanFactory $plans,
    ) {}

    public function handleText(string $sessionId, string $text, string $chatId, string $messageId, string $userId): bool
    {
        if ($text === '测试环境搭建') {
            $this->cancelCollectingSiteBuilds($sessionId);
            $this->cancelCollectingSiteClones($sessionId);
            $run = $this->createRun($sessionId, $chatId, $messageId, $userId, 'test', 'hyperv_bt', 'inspecting');
            InspectEnvironmentSetupJob::dispatch($run->uuid);
            $this->client->replyText($messageId, '正在检测现有测试环境；健康时直接复用，不会重建虚拟机。');

            return true;
        }

        if ($text === '正式环境搭建') {
            $this->cancelCollectingSiteBuilds($sessionId);
            $this->cancelCollectingSiteClones($sessionId);
            $run = $this->createRun($sessionId, $chatId, $messageId, $userId, 'production', 'pending', 'collecting');
            $run->forceFill(['wizard_step' => 'platform'])->save();
            $this->client->replyCard($messageId, $this->cards->platformCard($run));

            return true;
        }

        $active = EnvironmentSetupRun::query()
            ->where('session_id', $sessionId)
            ->where('status', 'collecting')
            ->latest('id')
            ->first();

        if ($active !== null) {
            if ($text === '/reset' || $text === '取消环境搭建') {
                $this->cancel($active);

                if ($text === '/reset') {
                    return false;
                }

                $this->client->replyText($messageId, '已取消环境搭建，后续消息将恢复正常客服处理。');

                return true;
            }

            if ($active->updated_at !== null && $active->updated_at->copy()->addMinutes(30)->isPast()) {
                $this->cancel($active);

                return false;
            }

            $this->continueWizard($active, $text, $messageId);

            return true;
        }

        return false;
    }

    public function credentialsSubmitted(EnvironmentSetupRun $run): bool
    {
        if ($run->status !== 'collecting' || $run->wizard_step !== 'credentials' || $run->credential_payload === null) {
            throw new \RuntimeException('当前任务不能接收凭证');
        }

        try {
            $plan = $this->plans->make($run);
        } catch (Throwable $e) {
            // 表单令牌已在 acceptForm 消费，必须把任务结束掉，避免用户无法再次提交。
            $run->forceFill([
                'status' => 'failed',
                'wizard_step' => null,
                'last_error' => '执行计划生成失败，请重新发起：'.mb_substr($e->getMessage(), 0, 300),
                'finished_at' => now(),
            ])->save();
            $this->credentials->purge($run);

            return false;
        }

        $run->forceFill(['wizard_step' => null])->save();
        $run->storePlan($plan);
        $token = Str::random(64);
        $run->prepareConfirmation($token, now()->addMinutes(5));

        try {
            $this->client->sendCard($run->chat_id, $this->cards->confirmationCard($run->fresh(), $token));

            return true;
        } catch (Throwable) {
            $run->forceFill([
                'status' => 'failed',
                'last_error' => '确认卡发送失败，凭证已清除，请重新发起正式环境搭建。',
                'finished_at' => now(),
            ])->save();
            $this->credentials->purge($run);

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>|null
     */
    public function handleAction(array $value, string $userId): ?array
    {
        $action = (string) ($value['action'] ?? '');

        if (! str_starts_with($action, 'environment_')) {
            return null;
        }

        $run = EnvironmentSetupRun::query()->where('uuid', (string) ($value['run_id'] ?? ''))->first();

        if ($run === null) {
            return $this->toast('error', '环境搭建任务不存在');
        }

        if (! hash_equals($run->user_id, $userId)) {
            return $this->toast('error', '只有任务发起人才能操作');
        }

        return match ($action) {
            'environment_select' => $this->selectPlatform($run, (string) ($value['platform'] ?? '')),
            'environment_confirm' => $this->confirm($run, $value),
            'environment_cancel' => $this->cancel($run),
            'environment_retry' => $this->retry($run),
            default => $this->toast('info', '暂不支持该操作'),
        };
    }

    private function continueWizard(EnvironmentSetupRun $run, string $text, string $messageId): void
    {
        $run->forceFill(['message_id' => $messageId])->save();

        if (self::containsCredentialMaterial($text)) {
            $this->client->replyText($messageId, '请不要在聊天中发送密码或私钥；当前输入未保存。需要凭证时会提供一次性安全表单。');

            return;
        }

        $step = (string) $run->wizard_step;

        if (in_array($step, ['platform', 'credentials'], true)) {
            $prompt = $step === 'platform' ? '请使用上方卡片选择目标平台。' : '请使用上方一次性安全表单提交凭证，不要在聊天中发送。';
            $this->client->replyText($messageId, $prompt);

            return;
        }

        $value = trim($text);
        $parameters = $run->parameters ?? [];
        $next = match ($step) {
            'domain' => $this->validDomain($value) ? 'host' : null,
            'host' => $this->validHost($value) ? 'port' : null,
            'port' => ctype_digit($value) && (int) $value >= 1 && (int) $value <= 65535 ? 'username' : null,
            'username' => preg_match('/^[A-Za-z0-9_.\\\\-]{1,64}$/', $value) === 1 ? 'credentials' : null,
            default => null,
        };

        if ($next === null) {
            $this->client->replyText($messageId, '输入格式不正确，请按上一步提示重新填写；不要包含空格、命令或凭证。');

            return;
        }

        $parameters[$step] = $step === 'port' ? (int) $value : $value;
        $run->forceFill(['parameters' => $parameters, 'wizard_step' => $next])->save();

        if ($next === 'credentials') {
            $token = $this->credentials->issueForm($run);
            $url = $this->credentialUrl($run, $token);
            $this->client->replyCard($messageId, $this->cards->credentialCard($run, $url));

            return;
        }

        $prompts = [
            'host' => '请输入服务器主机名或 IP（例如 server.example.com）。',
            'port' => $run->platform === 'windows' ? '请输入 WinRM HTTPS 端口（通常为 5986）。' : '请输入 SSH 端口（通常为 22）。',
            'username' => '请输入用于部署的系统用户名。',
        ];
        $this->client->replyText($messageId, $prompts[$next]);
    }

    private function credentialUrl(EnvironmentSetupRun $run, string $token): string
    {
        $url = URL::temporarySignedRoute('environment-setup.credentials.show', now()->addMinutes(10), [
            'run' => $run->uuid,
            'token' => $token,
        ]);

        // 签名保护完整性；传输层必须同时强制 HTTPS，不能沿用 HTTP APP_URL。
        return preg_replace('/^http:\/\//i', 'https://', $url) ?? $url;
    }

    /**
     * 只拦截明确的凭证形态；域名、主机名里出现的 secret/password 等词不算凭证。
     */
    public static function containsCredentialMaterial(string $text): bool
    {
        return preg_match(
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----|(?:password|passwd|secret|private[ _-]?key|密码|私钥)\s*[:=：]\s*\S/iu',
            $text,
        ) === 1;
    }

    private function validDomain(string $value): bool
    {
        return strlen($value) <= 253
            && filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && ! str_contains($value, '..');
    }

    private function validHost(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_IP) !== false || $this->validDomain($value);
    }

    /**
     * 环境搭建向导优先，同一会话里未完成的建站向导不再抢占后续消息。
     */
    private function cancelCollectingSiteBuilds(string $sessionId): void
    {
        SiteBuildRun::query()
            ->where('session_id', $sessionId)
            ->where('status', 'collecting')
            ->update(['status' => 'cancelled', 'wizard_step' => null, 'finished_at' => now()]);
    }

    /**
     * 环境搭建向导优先，同一会话里未完成的仿站向导不再抢占后续消息。
     */
    private function cancelCollectingSiteClones(string $sessionId): void
    {
        SiteCloneRun::query()
            ->where('session_id', $sessionId)
            ->whereIn('status', ['collecting', 'preflighting', 'awaiting_confirmation'])
            ->update([
                'status' => 'cancelled',
                'wizard_step' => null,
                'confirmation_expires_at' => null,
                'finished_at' => now(),
            ]);
    }

    private function createRun(
        string $sessionId,
        string $chatId,
        string $messageId,
        string $userId,
        string $environment,
        string $platform,
        string $status,
    ): EnvironmentSetupRun {
        return EnvironmentSetupRun::create([
            'uuid' => (string) Str::uuid(),
            'session_id' => $sessionId,
            'user_id' => $userId,
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'environment' => $environment,
            'platform' => $platform,
            'status' => $status,
            'parameters' => [],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function selectPlatform(EnvironmentSetupRun $run, string $platform): array
    {
        if ($run->status !== 'collecting' || $run->wizard_step !== 'platform') {
            return $this->toast('info', '平台选择已处理或任务已结束');
        }

        if (! in_array($platform, ['bt', 'cpanel', 'windows'], true)) {
            return $this->toast('error', '不支持该平台');
        }

        $run->forceFill(['platform' => $platform, 'wizard_step' => 'domain'])->save();
        $this->client->sendText($run->chat_id, '请输入正式站点域名（例如 shop.example.com），不要输入密码或私钥。');

        return $this->toast('success', '已选择平台，请填写域名');
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>
     */
    private function confirm(EnvironmentSetupRun $run, array $value): array
    {
        $planHash = (string) ($value['plan_hash'] ?? '');

        if ($run->status !== 'awaiting_confirmation') {
            return $this->toast('info', '该确认已处理或已失效');
        }

        if (! is_string($run->plan_hash) || ! hash_equals($run->plan_hash, $planHash)) {
            return $this->toast('error', '执行计划已变化，请重新确认');
        }

        if (! $run->confirm((string) ($value['token'] ?? ''), $run->user_id)) {
            return $this->toast('error', '确认无效或已过期');
        }

        ExecuteEnvironmentSetupJob::dispatch($run->uuid);

        return $this->toast('success', '已确认，执行计划已加入独立队列');
    }

    /**
     * @return array<string, mixed>
     */
    private function cancel(EnvironmentSetupRun $run): array
    {
        $result = DB::transaction(function () use ($run): array {
            $locked = EnvironmentSetupRun::query()->lockForUpdate()->find($run->getKey());

            if ($locked === null) {
                return ['error', '环境搭建任务不存在'];
            }

            if ($locked->status === 'running') {
                return ['error', '远程执行已开始，不能把卡片取消当作服务器停止；请等待完成通知'];
            }

            if (in_array($locked->status, ['succeeded', 'cancelled'], true)) {
                return ['info', '任务已结束'];
            }

            $locked->forceFill([
                'status' => 'cancelled',
                'wizard_step' => null,
                'finished_at' => now(),
                'confirmation_token_hash' => null,
                'confirmation_expires_at' => null,
            ])->save();
            $this->credentials->purge($locked);

            return ['success', '环境搭建任务已取消'];
        });

        return $this->toast($result[0], $result[1]);
    }

    /**
     * @return array<string, mixed>
     */
    private function retry(EnvironmentSetupRun $run): array
    {
        if ($run->status !== 'failed') {
            return $this->toast('info', '只有失败任务可以重试');
        }

        $this->credentials->purge($run);
        $run->forceFill([
            'result' => null,
            'last_error' => null,
            'started_at' => null,
            'finished_at' => null,
            'queued_at' => null,
            'confirmed_at' => null,
            'confirmation_token_hash' => null,
            'confirmation_expires_at' => null,
        ])->save();

        if ($run->environment === 'test') {
            if ($run->plan_json === null) {
                $run->forceFill(['status' => 'inspecting'])->save();
                InspectEnvironmentSetupJob::dispatch($run->uuid);
            } else {
                $run->forceFill(['status' => 'queued', 'queued_at' => now()])->save();
                ExecuteEnvironmentSetupJob::dispatch($run->uuid);
            }

            return $this->toast('success', '已重新加入环境检测或执行队列');
        }

        $run->forceFill([
            'status' => 'collecting',
            'wizard_step' => 'credentials',
            'plan_json' => null,
            'plan_hash' => null,
        ])->save();
        $token = $this->credentials->issueForm($run);
        $url = $this->credentialUrl($run, $token);
        $this->client->sendCard($run->chat_id, $this->cards->credentialCard($run, $url));

        return $this->toast('success', '请通过新的一次性表单重新提交凭证');
    }

    /**
     * @return array<string, mixed>
     */
    private function toast(string $type, string $content): array
    {
        return ['toast' => ['type' => $type, 'content' => $content]];
    }
}
