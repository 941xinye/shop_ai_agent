<?php

namespace App\Jobs;

use App\Models\StoreWebhookLog;
use App\Services\AgentNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 异步处理 Webhook 事件。
 *
 * Shopify/WooCommerce 的订单/商品/库存事件到达后，不阻塞 Webhook 响应（Controller
 * 已在进队列前返回 200），这里做真正的业务处理：
 *
 *   1. 解析事件 → 提取 order_id / product_id / inventory_delta 等
 *   2. 写入 agent_agent_notifications 表（或直接触发 Agent 通知）
 *   3. 日志落库方便追查
 *
 * 这是最薄的一层——复杂的事件路由和通知策略放在 AgentNotificationService。
 */
class StoreWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // 最多重试 3 次；依赖 event_id 幂等去重，重复消费不会产生重复通知
    public int $tries = 3;

    // 每次重试前退避 30 秒，给下游通道恢复时间
    public int $backoff = 30;

    /**
     * @param  int  $logId  StoreWebhookLog 主键，任务据此取出原始事件
     */
    public function __construct(
        public int $logId,
    ) {}

    /**
     * 取出日志记录 → 归一化事件 → 派发通知 → 标记已处理。
     *
     * 若日志记录已不存在（被清理），记 warning 后直接返回，不视为失败。
     *
     * @param  AgentNotificationService  $notifier  事件通知服务
     */
    public function handle(AgentNotificationService $notifier): void
    {
        $log = StoreWebhookLog::find($this->logId);

        if ($log === null) {
            Log::channel('agent')->warning('webhook_job_log_not_found', ['log_id' => $this->logId]);

            return;
        }

        // 事件归一化：不同 provider / topic → 统一结构
        $event = $this->normalize($log->provider, $log->topic, $log->payload_json ?? []);

        // 派发通知（由 AgentNotificationService 决定：广播/写数据库/触发队列等）
        $notifier->dispatchEvent($log->store_name, $log->provider, $log->topic, $event);

        // 标记已处理
        $log->update(['processed' => true]);
    }

    /**
     * 超过重试次数仍失败时的回调：记录 agent 日志，processed 保持 false 便于人工补偿。
     *
     * @param  Throwable  $e  最终异常
     */
    public function failed(Throwable $e): void
    {
        Log::channel('agent')->error('webhook_job_failed', [
            'log_id' => $this->logId,
            'error' => $e->getMessage(),
        ]);
    }

    /**
     * 把 Shopify/WooCommerce 的原始 payload 归一化成统一事件结构。
     *
     * @return array{
     *   resource: string,      // orders / products / inventory
     *   action: string,        // create / update / delete / paid / fulfilled
     *   order_id?: string,
     *   product_id?: string,
     *   email?: string,
     *   status?: string,
     *   amount?: float,
     *   extra: array<string, mixed>,
     * }
     */
    private function normalize(string $provider, string $topic, array $payload): array
    {
        // Shopify topic 格式: orders/create, products/update
        // WooCommerce topic 格式: woocommerce_order_created, woocommerce_product_updated
        // 这里做宽松解析，提取 resource + action

        $resource = 'unknown';
        $action = 'unknown';

        if (str_contains($topic, '/')) {
            [$resource, $action] = explode('/', $topic, 2);
        } elseif (preg_match('/woocommerce_(\w+)_(created|updated|deleted|restored|paid|refunded)/i', $topic, $m)) {
            $resource = $m[1];
            $action = $m[2];
        }

        $normalized = [
            'resource' => strtolower($resource),
            'action' => strtolower($action),
            'extra' => [],
        ];

        // orders/* → 提取关键字段
        if ($normalized['resource'] === 'orders' || $normalized['resource'] === 'order') {
            $normalized['order_id'] = (string) ($payload['id'] ?? $payload['order_id'] ?? '');
            $normalized['email'] = $payload['email'] ?? ($payload['billing']['email'] ?? null);
            $normalized['status'] = $payload['financial_status'] ?? $payload['status'] ?? null;
            $normalized['amount'] = isset($payload['total_price']) ? (float) $payload['total_price'] : null;
        }

        // products/*
        if ($normalized['resource'] === 'products' || $normalized['resource'] === 'product') {
            $normalized['product_id'] = (string) ($payload['id'] ?? $payload['product_id'] ?? '');
        }

        // 原文存一份方便回溯
        $normalized['extra'] = [
            'provider' => $provider,
            'topic' => $topic,
        ];

        return $normalized;
    }
}
