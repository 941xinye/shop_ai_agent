<?php

namespace App\Agent\Integrations;

use App\Agent\AssistantMenu;
use App\Agent\CustomerServiceAgent;
use App\Agent\EnvironmentSetup\EnvironmentSetupAgent;
use App\Agent\EnvironmentSetup\EnvironmentSitesAgent;
use App\Agent\EnvironmentSetup\SiteBuildAgent;
use App\Agent\SiteClone\SiteCloneAgent;
use App\Agent\Team\ContentTasks;
use App\Agent\Team\ListingReview;
use App\Jobs\FeishuMessageJob;
use App\Services\StoreAlertCases;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 飞书机器人入口。
 *
 * 职责边界：
 *   - 解析 im.message.receive_v1 事件，做幂等校验
 *   - 生成用户级 session，避免同群多人串上下文
 *   - 斜杠指令走快速路径（/help、/reset 立即回复；/order、/product 派发队列）
 *   - 普通消息派发队列，保证 Webhook 3 秒内返回
 */
class FeishuBot
{
    public const HELP_TEXT = <<<'TEXT'
我能帮你：
• 订单与物流：查订单状态、物流轨迹，例「A1001 到哪了？」
• 商品：搜索、详情、库存，例「有蓝牙耳机吗？」「prod_001 有货吗？」
• 运费：说「寄到美国 1.5 公斤多少钱？」
• 售后：退货政策、优惠券，例「电子品类怎么退货？」「WELCOME10 能用吗？」
• 站点：查看或切换站点，例「有哪些站点？」「切到美国站」
• 环境搭建：输入「测试环境搭建」或「正式环境搭建」
• 建站环境：输入「切换测试环境」或「切换正式环境」，选择会持续保留
• 环境站点：输入「查询当前环境」「环境站点列表」，删除请输入「删除站点 <访问地址或站点标识>」
• 一键建站：切换默认建站环境并确认环境就绪后，输入「一键建站」创建新站点
• 一键仿站：输入「一键仿站」，按提示回复源站地址与目标站点；只仿视觉，保留 WooCommerce 功能页原生逻辑
• 建站系列：输入「菜单」查看采集、导入入口（后两项规划中）
• 人工客服：投诉、纠纷或需要人工时，说「转人工」

快捷指令：
/help — 查看帮助
内容矩阵 <站点标识> <SKU> <评论页 URL 或粘贴评论> — 每行一条，一条起，按原文分析并生成草稿
补充评论 <任务号> <新增评论> — 每行一条，合并去重后生成新任务，保留原稿
商品体检 / 批量草稿 <站点标识> <SKU1> <SKU2> — 最多 10 件，草稿仅依据商品事实
批次状态 / 取消批次 <批次号> — 查看进度或停止未完成的商品
任务状态 <任务号> / 取消任务 <任务号>
任务中心 [状态] [页码] / 任务详情 <任务号>
未解决异常 [页码] / 异常列表 [待认领|处理中|我的|已处理] [页码]
异常详情 <编号> / 认领异常 <编号> / 处理异常 <编号> <处理结果>
转派异常 <编号> @新负责人 / 异常列表 超时 / 异常统计 [7|30]
文章预览 <任务号> — 复核后由发起人按提示批准，仅创建 WordPress 草稿
文章状态 <任务号> / 待核对文章 [页码] — 查看本人当前会话中的草稿状态
核对文章 <任务号> [草稿ID] — 只读核对写入结果，不重复创建
重试任务 <任务号> — 仅失败或已取消的任务，重新生成可能产生费用
/menu — 打开建站助手菜单
/order <订单号> — 直接查订单
/product <关键词> — 直接搜商品
/reset — 重置当前会话
TEXT;

    public function __construct(
        private readonly FeishuClient $client,
        private readonly CustomerServiceAgent $agent,
        private readonly CurrentStoreManager $stores,
        private readonly EnvironmentSetupAgent $environmentSetup,
        private readonly SiteBuildAgent $siteBuild,
        private readonly EnvironmentSitesAgent $environmentSites,
        private readonly SiteCloneAgent $siteClone,
        private readonly AssistantMenu $menu,
        private readonly ContentTasks $tasks,
        private readonly StoreAlertCases $cases,
    ) {}

    /**
     * 会话 ID：群聊 + 用户维度隔离，避免多人共享上下文。
     */
    public static function sessionId(string $chatId, string $userId): string
    {
        return "feishu_{$chatId}_{$userId}";
    }

    public function isStoreAlertCommand(array $payload): bool
    {
        $message = $payload['event']['message'] ?? null;

        return is_array($message) && ($message['message_type'] ?? '') === 'text'
            && StoreAlertCases::matches($this->extractText($message));
    }

    /**
     * 处理已解密、已校验 token 的事件。
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleIncoming(array $payload): void
    {
        try {
            $this->processIncoming($payload);
        } catch (Throwable $e) {
            Log::channel('agent')->error('feishu_handle_incoming_failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 长连接消息失败时释放幂等标记，让调用方拒绝 ACK 并等待重试。
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleIncomingOrFail(array $payload): void
    {
        $header = $payload['header'] ?? [];

        try {
            $this->processIncoming($payload);
        } catch (Throwable $e) {
            if (is_array($header)) {
                $this->releaseEvent($header);
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processIncoming(array $payload): void
    {
        $header = $payload['header'] ?? [];

        if (($header['event_type'] ?? '') !== 'im.message.receive_v1') {
            return;
        }

        if (! $this->claimEvent($header)) {
            return;
        }

        $event = $payload['event'] ?? [];
        $message = $event['message'] ?? [];
        $messageId = (string) ($message['message_id'] ?? '');

        if ($messageId === '') {
            return;
        }

        if (($message['message_type'] ?? '') !== 'text') {
            $this->client->replyText($messageId, '目前只支持文本消息，请直接输入问题。');

            return;
        }

        $text = $this->extractText($message);

        if ($text === '') {
            return;
        }

        $chatId = (string) ($message['chat_id'] ?? '');
        $userId = (string) ($event['sender']['sender_id']['open_id'] ?? 'unknown');

        $sessionId = self::sessionId($chatId, $userId);

        $actor = ($event['sender']['sender_type'] ?? 'user') === 'user' ? $userId : '';
        $target = str_starts_with($text, '转派异常') ? $this->transferTarget($message) : null;
        $reply = $this->cases->command($text, $chatId, $actor, $messageId, $target);
        if ($reply !== null) {
            $this->client->replyText($messageId, $reply);

            return;
        }

        if ($this->tasks->handleText($text, $sessionId, $chatId, $userId, $messageId)) {
            return;
        }

        // 菜单优先于各向导，避免处于收集状态的向导把「菜单」当成无效输入。
        if ($text === '菜单') {
            $this->client->replyCard($messageId, $this->menu->card());

            return;
        }

        // 建站入口、环境切换、模板站设置、环境站点管理与仿站入口优先于其他向导，避免进行中的向导把这些确定性指令当成普通输入。
        if (in_array($text, ['一键建站', '切换测试环境', '切换正式环境'], true) || str_starts_with($text, '设置模板站')) {
            if ($this->siteBuild->handleText($sessionId, $text, $chatId, $messageId, $userId)) {
                return;
            }
        }

        if (in_array($text, [SiteCloneAgent::PHRASE, SiteCloneAgent::CANCEL_PHRASE], true)
            && $this->siteClone->handleText($sessionId, $text, $chatId, $messageId, $userId)) {
            return;
        }

        if ($this->isEnvironmentSitesCommand($text)
            && $this->environmentSites->handleText($sessionId, $text, $chatId, $messageId, $userId)) {
            return;
        }

        if ($this->environmentSetup->handleText($sessionId, $text, $chatId, $messageId, $userId)) {
            return;
        }

        if ($this->siteBuild->handleText($sessionId, $text, $chatId, $messageId, $userId)) {
            return;
        }

        if ($this->siteClone->handleText($sessionId, $text, $chatId, $messageId, $userId)) {
            return;
        }

        $this->dispatchOrReply($sessionId, $text, $chatId, $messageId);
    }

    /**
     * 处理卡片按钮回调，返回飞书要求的同步响应（toast）。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handleCardAction(array $payload): array
    {
        $header = $payload['header'] ?? [];

        try {
            if (($header['event_type'] ?? '') !== 'card.action.trigger') {
                return $this->toast('info', '暂不支持该事件');
            }

            $event = $payload['event'] ?? [];
            $value = $event['action']['value'] ?? [];
            $value = is_array($value) ? $value : [];
            $action = (string) ($value['action'] ?? '');
            $userId = (string) ($event['operator']['open_id'] ?? 'unknown');

            if (str_starts_with($action, 'listing_')) {
                return app(ListingReview::class)->action($value, $userId,
                    (string) ($event['context']['open_chat_id'] ?? ''), (string) ($event['context']['open_message_id'] ?? ''));
            }

            if (str_starts_with($action, 'menu_')) {
                if (! $this->claimEvent($header)) {
                    return $this->toast('info', '该操作已处理');
                }

                $chatId = (string) ($event['context']['open_chat_id'] ?? '');
                $messageId = (string) ($event['context']['open_message_id'] ?? '');

                return $this->menu->handleAction(
                    $value,
                    self::sessionId($chatId, $userId),
                    $chatId,
                    $messageId,
                    $userId,
                ) ?? $this->toast('info', '暂不支持该操作');
            }

            if (str_starts_with($action, 'environment_')) {
                if (! $this->claimEvent($header)) {
                    return $this->toast('info', '该操作已处理');
                }

                return $this->environmentSetup->handleAction($value, $userId)
                    ?? $this->toast('info', '暂不支持该操作');
            }

            if (str_starts_with($action, 'site_build_')) {
                if (! $this->claimEvent($header)) {
                    return $this->toast('info', '该操作已处理');
                }

                return $this->siteBuild->handleAction($value, $userId)
                    ?? $this->toast('info', '暂不支持该操作');
            }

            if (str_starts_with($action, 'site_clone_')) {
                if (! $this->claimEvent($header)) {
                    return $this->toast('info', '该操作已处理');
                }

                return $this->siteClone->handleAction($value, $userId)
                    ?? $this->toast('info', '暂不支持该操作');
            }

            $query = trim((string) ($value['query'] ?? ''));

            if ($query === '') {
                return $this->toast('info', '暂不支持该操作');
            }

            if (! $this->claimEvent($header)) {
                return $this->toast('info', '该操作已处理');
            }

            $chatId = (string) ($event['context']['open_chat_id'] ?? '');
            $messageId = (string) ($event['context']['open_message_id'] ?? '');

            FeishuMessageJob::dispatch(self::sessionId($chatId, $userId), $query, $chatId, $messageId);

            return $this->toast('info', '正在处理，请稍候…');
        } catch (Throwable $e) {
            if (is_array($header)) {
                $this->releaseEvent($header);
            }

            Log::channel('agent')->error('feishu_handle_card_failed', [
                'error' => $e->getMessage(),
            ]);

            return $this->toast('error', '处理失败，请稍后再试');
        }
    }

    /**
     * 环境站点管理的确定性指令，需要在其他向导之前拦截。
     */
    private function isEnvironmentSitesCommand(string $text): bool
    {
        return in_array($text, [EnvironmentSitesAgent::CURRENT_PHRASE, EnvironmentSitesAgent::LIST_PHRASE], true)
            || str_starts_with($text, EnvironmentSitesAgent::DELETE_PREFIX)
            || str_starts_with($text, EnvironmentSitesAgent::CONFIRM_PREFIX);
    }

    /**
     * 解析斜杠指令；非指令返回 null，交给完整 Agent 循环。
     *
     * @return array{name: string, tool?: string, args?: array<string, string>}|null
     */
    public static function parseCommand(string $text): ?array
    {
        if (! str_starts_with($text, '/')) {
            return null;
        }

        $parts = preg_split('/\s+/u', ltrim(substr($text, 1)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $name = mb_strtolower((string) array_shift($parts));
        $rest = trim(implode(' ', $parts));

        return match ($name) {
            'help' => ['name' => 'help'],
            'menu' => ['name' => 'menu'],
            'reset' => ['name' => 'reset'],
            'order' => ['name' => 'order', 'tool' => 'query_order', 'args' => ['order_id' => $rest]],
            'product' => ['name' => 'product', 'tool' => 'search_product', 'args' => ['keyword' => $rest]],
            default => ['name' => 'unknown'],
        };
    }

    /**
     * @param  array{name: string, tool?: string, args?: array<string, string>}  $command
     */
    private function dispatchOrReply(string $sessionId, string $text, string $chatId, string $messageId): void
    {
        $command = self::parseCommand($text);

        if ($command === null) {
            FeishuMessageJob::dispatch($sessionId, $text, $chatId, $messageId);

            return;
        }

        switch ($command['name']) {
            case 'help':
                $this->client->replyText($messageId, self::HELP_TEXT);

                return;

            case 'menu':
                $this->client->replyCard($messageId, $this->menu->card());

                return;

            case 'reset':
                $this->agent->reset($sessionId);
                $this->stores->clear($sessionId);
                $this->client->replyText($messageId, '会话已重置，可以重新开始提问。');

                return;

            case 'order':
                if (($command['args']['order_id'] ?? '') === '') {
                    $this->client->replyText($messageId, '用法：/order <订单号>，例如 /order A1001');

                    return;
                }
                FeishuMessageJob::dispatch($sessionId, $text, $chatId, $messageId, $command);

                return;

            case 'product':
                if (($command['args']['keyword'] ?? '') === '') {
                    $this->client->replyText($messageId, '用法：/product <关键词>，例如 /product 耳机');

                    return;
                }
                FeishuMessageJob::dispatch($sessionId, $text, $chatId, $messageId, $command);

                return;

            default:
                $this->client->replyText($messageId, "未知指令。\n\n".self::HELP_TEXT);

                return;
        }
    }

    private function transferTarget(array $message): ?string
    {
        $raw = json_decode($message['content'], true)['text'] ?? '';
        if (! preg_match('/转派异常\s+[Aa]\d+\s+(\S+)\s*$/uD', $raw, $matches)) {
            return null;
        }
        foreach ($message['mentions'] ?? [] as $mention) {
            if (($mention['key'] ?? null) === $matches[1]) {
                $target = $mention['id']['open_id'] ?? null;

                return is_string($target) ? $target : null;
            }
        }

        return null;
    }

    /**
     * 提取文本并去掉群聊 @机器人 的占位符。
     *
     * @param  array<string, mixed>  $message
     */
    private function extractText(array $message): string
    {
        $content = json_decode((string) ($message['content'] ?? ''), true);
        $text = is_array($content) ? (string) ($content['text'] ?? '') : '';

        foreach ($message['mentions'] ?? [] as $mention) {
            $key = (string) ($mention['key'] ?? '');

            if ($key !== '') {
                $text = str_replace($key, '', $text);
            }
        }

        return trim($text);
    }

    /**
     * 飞书可能重试同一事件，用 event_id 做幂等。
     *
     * @param  array<string, mixed>  $header
     */
    private function claimEvent(array $header): bool
    {
        $eventId = (string) ($header['event_id'] ?? '');

        if ($eventId === '') {
            return true;
        }

        return Cache::add('feishu:event:'.$eventId, true, now()->addMinutes(10));
    }

    /**
     * @param  array<string, mixed>  $header
     */
    private function releaseEvent(array $header): void
    {
        $eventId = (string) ($header['event_id'] ?? '');

        if ($eventId !== '') {
            Cache::forget('feishu:event:'.$eventId);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toast(string $type, string $content): array
    {
        return ['toast' => ['type' => $type, 'content' => $content]];
    }
}
