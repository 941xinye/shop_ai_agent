<?php

namespace App\Agent\SiteClone;

use App\Agent\EnvironmentSetup\EnvironmentSiteCatalog;
use App\Agent\EnvironmentSetup\SiteBuildAgent;
use App\Agent\Integrations\FeishuClient;
use App\Jobs\CrawlSiteCloneJob;
use App\Jobs\DeploySiteCloneJob;
use App\Jobs\PreflightSiteCloneJob;
use App\Models\EnvironmentSetupRun;
use App\Models\SiteBuildRun;
use App\Models\SiteCloneRun;
use Illuminate\Support\Str;
use Throwable;

/**
 * 一键仿站向导：固定短语、站点选择、授权确认、取消/重试与下载链接。
 *
 * 所有动作都走确定性流程，不交给 LLM 判断抓取地址或参数。
 */
class SiteCloneAgent
{
    public const PHRASE = '一键仿站';

    public const CANCEL_PHRASE = '取消仿站';

    public function __construct(
        private readonly FeishuClient $client,
        private readonly SiteCloneCardBuilder $cards,
        private readonly SiteBuildAgent $siteBuild,
        private readonly EnvironmentSiteCatalog $catalog,
        private readonly SafeUrlFetcher $fetcher,
    ) {}

    public function handleText(string $sessionId, string $text, string $chatId, string $messageId, string $userId): bool
    {
        if ($text === self::PHRASE) {
            $this->start($sessionId, $chatId, $messageId, $userId);

            return true;
        }

        $active = SiteCloneRun::query()
            ->where('session_id', $sessionId)
            ->whereIn('status', ['collecting', 'preflighting', 'awaiting_confirmation'])
            ->latest('id')
            ->first();

        if ($active === null) {
            return false;
        }

        if (in_array($text, ['/reset', self::CANCEL_PHRASE], true)) {
            $this->cancelRun($active);

            if ($text === '/reset') {
                return false;
            }

            $this->client->replyText($messageId, '已取消一键仿站，后续消息将恢复正常客服处理。');

            return true;
        }

        if ($active->status !== 'collecting') {
            return false;
        }

        if ($active->updated_at !== null && $active->updated_at->copy()->addMinutes(30)->isPast()) {
            $this->cancelRun($active);

            return false;
        }

        $this->continueWizard($active, $text, $messageId);

        return true;
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, mixed>|null
     */
    public function handleAction(array $value, string $userId): ?array
    {
        $action = (string) ($value['action'] ?? '');

        if (! str_starts_with($action, 'site_clone_')) {
            return null;
        }

        $run = SiteCloneRun::query()->where('uuid', (string) ($value['run_id'] ?? ''))->first();

        if ($run === null) {
            return $this->toast('error', '仿站任务不存在');
        }

        if (! hash_equals((string) $run->user_id, $userId)) {
            return $this->toast('error', '只有任务发起人才能操作');
        }

        return match ($action) {
            'site_clone_confirm' => $this->confirm($run, (string) ($value['plan_hash'] ?? '')),
            'site_clone_cancel' => $this->cancel($run),
            'site_clone_retry' => $this->retry($run),
            'site_clone_download' => $this->download($run),
            'site_clone_deploy' => $this->deploy($run, (string) ($value['token'] ?? '')),
            default => $this->toast('info', '暂不支持该操作'),
        };
    }

    /**
     * 其他向导启动时调用，取消本会话仍在收集或待确认的仿站任务。
     */
    public function cancelCollecting(string $sessionId): void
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

    private function start(string $sessionId, string $chatId, string $messageId, string $userId): void
    {
        $environment = $this->siteBuild->defaultEnvironment($sessionId);

        if ($environment === null) {
            $this->client->replyText($messageId, '请先单独切换默认建站环境：输入「切换测试环境」或「切换正式环境」，再输入「一键仿站」。');

            return;
        }

        $sites = $this->catalog->list($environment);

        if ($sites === []) {
            $this->client->replyText($messageId, '当前环境还没有可用站点。请先完成一键建站或添加站点配置，再发起一键仿站。');

            return;
        }

        $this->cancelCollecting($sessionId);
        $this->cancelOtherWizards($sessionId);

        $run = SiteCloneRun::create([
            'uuid' => (string) Str::uuid(),
            'session_id' => $sessionId,
            'user_id' => $userId,
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'environment' => $environment,
            'status' => 'collecting',
            'wizard_step' => 'source_url',
            'parameters' => [
                'environment' => $environment,
                'sites' => array_map(static fn (array $site): array => [
                    'name' => $site['name'],
                    'label' => $site['label'],
                    'url' => $site['url'],
                ], $sites),
                'include_sample_products' => true,
            ],
        ]);

        $siteList = implode('、', array_map(static fn (array $site): string => $site['name'], $sites));

        $this->client->replyText($messageId, sprintf(
            "请回复仿站源站地址，并附带目标站点标识（用空格分隔）：\nhttps://源站地址 站点标识\n\n目标环境：%s\n可用站点：%s\n\n发起即表示你已获得源站的复制与素材使用授权。只仿视觉，WooCommerce 功能页保留原生逻辑。",
            $environment === 'production' ? '正式环境' : '测试环境',
            $siteList,
        ));
    }

    private function continueWizard(SiteCloneRun $run, string $text, string $messageId): void
    {
        $run->forceFill(['message_id' => $messageId])->save();
        $parameters = (array) ($run->parameters ?? []);
        $step = (string) $run->wizard_step;

        if ($step === 'source_url') {
            $parts = preg_split('/\s+/u', trim($text), 2) ?: [];
            $rawUrl = trim((string) ($parts[0] ?? ''));
            $siteKey = trim((string) ($parts[1] ?? ''));

            try {
                $sourceUrl = $this->fetcher->normalizeUrl($rawUrl);
            } catch (Throwable $e) {
                $this->client->replyText($messageId, '源站地址不合法：'.$e->getMessage().'。请回复 https:// 开头的地址。');

                return;
            }

            $parameters['source_url'] = $sourceUrl;

            if ($siteKey === '') {
                $run->forceFill(['parameters' => $parameters, 'wizard_step' => 'site_id'])->save();
                $this->client->replyText($messageId, '请回复目标站点标识（例如 local），可从以下站点中选择：'.$this->siteNames($run));

                return;
            }

            $site = $this->resolveSite($run, $siteKey);

            if ($site === null) {
                $run->forceFill(['parameters' => $parameters])->save();
                $this->client->replyText($messageId, '未找到目标站点「'.$siteKey.'」。请回复以下站点标识之一：'.$this->siteNames($run));

                return;
            }

            if ($this->sameHost($sourceUrl, (string) $site['url'])) {
                $run->forceFill(['parameters' => $parameters])->save();
                $this->client->replyText($messageId, '源站不能是目标站点本身，请换一个已获授权的源站地址。');

                return;
            }

            $this->beginPreflight($run, $parameters, $site);

            return;
        }

        if ($step === 'site_id') {
            $site = $this->resolveSite($run, trim($text));

            if ($site === null) {
                $this->client->replyText($messageId, '未找到目标站点，请回复以下站点标识之一：'.$this->siteNames($run));

                return;
            }

            $sourceUrl = (string) ($parameters['source_url'] ?? '');

            if ($sourceUrl === '' || $this->sameHost($sourceUrl, (string) $site['url'])) {
                $this->client->replyText($messageId, '源站地址无效或与目标站点相同，请重新输入「一键仿站」发起。');

                return;
            }

            $this->beginPreflight($run, $parameters, $site);

            return;
        }

        $this->client->replyText($messageId, '请回复「取消仿站」后重新输入「一键仿站」发起。');
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array{name: string, label: string, url: string, driver: string, source: string}  $site
     */
    private function beginPreflight(SiteCloneRun $run, array $parameters, array $site): void
    {
        $parameters['source_url'] = (string) ($parameters['source_url'] ?? '');
        $parameters['site_id'] = $site['name'];
        $parameters['site_name'] = $site['label'] !== '' ? $site['label'] : $site['name'];
        $parameters['site_url'] = $site['url'];

        $run->forceFill([
            'site_id' => $site['name'],
            'source_url' => $parameters['source_url'],
            'status' => 'preflighting',
            'wizard_step' => null,
            'parameters' => $parameters,
            'result' => null,
            'last_error' => null,
            'finished_at' => null,
        ])->save();

        PreflightSiteCloneJob::dispatch($run->uuid);
        $this->client->replyCard($run->message_id ?? $run->uuid, $this->cards->statusCard($run->fresh()));
    }

    /**
     * @return array{name: string, label: string, url: string, driver: string, source: string}|null
     */
    private function resolveSite(SiteCloneRun $run, string $key): ?array
    {
        $key = mb_strtolower(trim($key));

        if ($key === '') {
            return null;
        }

        $normalizedUrl = mb_strtolower(rtrim($key, '/'));

        foreach ($this->catalog->list((string) $run->environment) as $site) {
            if (mb_strtolower($site['name']) === $key || mb_strtolower(rtrim($site['url'], '/')) === $normalizedUrl) {
                return $site;
            }
        }

        return null;
    }

    private function siteNames(SiteCloneRun $run): string
    {
        $names = array_map(
            static fn (array $site): string => $site['name'],
            $this->catalog->list((string) $run->environment),
        );

        return $names === [] ? '当前环境暂无站点' : implode('、', $names);
    }

    private function sameHost(string $sourceUrl, string $siteUrl): bool
    {
        $sourceHost = mb_strtolower((string) parse_url($sourceUrl, PHP_URL_HOST));
        $siteHost = mb_strtolower((string) parse_url($siteUrl, PHP_URL_HOST));

        return $sourceHost !== '' && $sourceHost === $siteHost;
    }

    /**
     * @return array<string, mixed>
     */
    private function confirm(SiteCloneRun $run, string $planHash): array
    {
        if ($run->status !== 'awaiting_confirmation') {
            return $this->toast('info', '该确认已处理或已失效');
        }

        if ($planHash === '' || $run->plan_hash === null || ! hash_equals((string) $run->plan_hash, $planHash)) {
            return $this->toast('error', '仿站计划已变化，请重新预检');
        }

        if ($run->confirmation_expires_at === null || $run->confirmation_expires_at->isPast()) {
            return $this->toast('error', '确认已过期，请点击「重新预检」');
        }

        $updated = SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->where('status', 'awaiting_confirmation')
            ->where('plan_hash', $planHash)
            ->where('confirmation_expires_at', '>', now())
            ->update([
                'status' => 'queued',
                'wizard_step' => null,
                'confirmation_expires_at' => null,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return $this->toast('info', '该确认已被处理');
        }

        CrawlSiteCloneJob::dispatch($run->uuid);

        return $this->toast('success', '已确认授权，仿站任务已加入队列');
    }

    /**
     * @return array<string, mixed>
     */
    private function cancel(SiteCloneRun $run): array
    {
        if (in_array($run->status, ['succeeded', 'cancelled', 'failed'], true)) {
            return $this->toast('info', '任务已结束');
        }

        if (in_array($run->status, ['queued', 'crawling', 'packaging'], true)) {
            return $this->toast('info', '任务已开始执行，不能取消；请等待结果');
        }

        $updated = SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->whereIn('status', ['collecting', 'preflighting', 'awaiting_confirmation'])
            ->update([
                'status' => 'cancelled',
                'wizard_step' => null,
                'confirmation_expires_at' => null,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

        return $updated === 1
            ? $this->toast('success', '已取消一键仿站')
            : $this->toast('info', '任务状态已变化，请刷新');
    }

    /**
     * @return array<string, mixed>
     */
    private function retry(SiteCloneRun $run): array
    {
        if ($run->status !== 'failed') {
            return $this->toast('info', '只有失败任务可以重新预检');
        }

        if (($run->source_url === null || $run->source_url === '') && (string) ($run->parameters['source_url'] ?? '') === '') {
            return $this->toast('error', '缺少源站地址，请重新输入「一键仿站」发起');
        }

        $updated = SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->where('status', 'failed')
            ->update([
                'status' => 'preflighting',
                'wizard_step' => null,
                'plan_hash' => null,
                'confirmation_expires_at' => null,
                'result' => null,
                'last_error' => null,
                'finished_at' => null,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            return $this->toast('info', '任务状态已变化，请刷新');
        }

        PreflightSiteCloneJob::dispatch($run->uuid);

        return $this->toast('success', '已重新预检，完成后需再次确认授权');
    }

    /**
     * @return array<string, mixed>
     */
    private function deploy(SiteCloneRun $run, string $token): array
    {
        $result = $run->result;
        if ($run->status !== 'succeeded' || ! $run->artifact_expires_at?->isFuture() || $token === ''
            || ! hash_equals($result['deploy_token'] ?? '', $token)) {
            return $this->toast('error', '部署确认已失效或已使用');
        }
        try {
            app(CloneDeployment::class)->target($run);
        } catch (SiteCloneException $e) {
            return $this->toast('error', $e->getMessage());
        }
        unset($result['deploy_token']);
        $claimed = SiteCloneRun::whereKey($run->id)->where('status', 'succeeded')
            ->where('result->deploy_token', $token)->where('artifact_expires_at', '>', now())
            ->update(['status' => 'deploy_queued', 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'finished_at' => null]);
        if (! $claimed) {
            return $this->toast('info', '部署已提交或已过期');
        }
        try {
            DeploySiteCloneJob::dispatch($run->uuid);
        } catch (Throwable $e) {
            (new DeploySiteCloneJob($run->uuid))->failed($e);

            return $this->toast('error', '部署队列不可用');
        }

        return $this->toast('success', '已提交部署和视觉验收任务');
    }

    private function download(SiteCloneRun $run): array
    {
        $url = $this->cards->downloadUrl($run);

        if ($url === null) {
            return $this->toast('info', '下载链接已过期或产物不可用；请在有效期内从完成卡片下载');
        }

        $this->client->sendText($run->chat_id, '主题素材包下载（24 小时内有效）：'.$url);

        return $this->toast('success', '下载链接已发送');
    }

    private function cancelRun(SiteCloneRun $run): void
    {
        SiteCloneRun::query()
            ->whereKey($run->getKey())
            ->whereIn('status', ['collecting', 'preflighting', 'awaiting_confirmation'])
            ->update([
                'status' => 'cancelled',
                'wizard_step' => null,
                'confirmation_expires_at' => null,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /**
     * 新向导优先：同会话里仍在收集的建站与环境搭建向导不再抢占后续消息。
     */
    private function cancelOtherWizards(string $sessionId): void
    {
        SiteBuildRun::query()
            ->where('session_id', $sessionId)
            ->where('status', 'collecting')
            ->update(['status' => 'cancelled', 'wizard_step' => null, 'finished_at' => now()]);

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
