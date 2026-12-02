<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Agent 通知服务 —— 接收独立站事件，通过可用通道（飞书 / 数据库 / 广播）推送给 Agent 会话。
 *
 * 目前是薄实现：记录日志 + 预留通道。Phase 6 飞书接入后补上 FeishuBot 调用。
 */
class AgentNotificationService
{
    /**
     * Webhook 事件路由 → 通知。
     *
     * @param  array<string, mixed>  $normalizedEvent  StoreWebhookJob::normalize 后的统一结构
     */
    public function dispatchEvent(string $storeName, string $provider, string $topic, array $normalizedEvent): void
    {
        Log::channel('agent')->info('store_event_received', [
            'store' => $storeName,
            'provider' => $provider,
            'topic' => $topic,
            'event' => $normalizedEvent,
        ]);

        // --- 路由表：哪些事件值得通知 ---
        $notifiable = match (true) {
            // 新订单创建 → 通知"有新订单"
            ($normalizedEvent['resource'] ?? '') === 'orders' && ($normalizedEvent['action'] ?? '') === 'create',
            ($normalizedEvent['resource'] ?? '') === 'orders' && ($normalizedEvent['action'] ?? '') === 'paid' => 'order_received',

            // 订单发货 → 更新物流
            ($normalizedEvent['resource'] ?? '') === 'orders' && ($normalizedEvent['action'] ?? '') === 'fulfilled',
            ($normalizedEvent['resource'] ?? '') === 'orders' && ($normalizedEvent['action'] ?? '') === 'update' => 'order_updated',

            // 低库存 → 预警
            ($normalizedEvent['resource'] ?? '') === 'inventory' && ($normalizedEvent['action'] ?? '') === 'update' => 'inventory_changed',

            default => null,
        };

        if ($notifiable === null) {
            return;
        }

        $this->routeToChannels($notifiable, $storeName, $normalizedEvent);
    }

    /**
     * 分发给具体通道。Phase 6 会加上 FeishuBot::replyText()。
     */
    private function routeToChannels(string $kind, string $storeName, array $event): void
    {
        switch ($kind) {
            case 'order_received':
                Log::channel('agent')->info('agent_notify_new_order', [
                    'store' => $storeName,
                    'order_id' => $event['order_id'] ?? null,
                    'email' => $event['email'] ?? null,
                    'amount' => $event['amount'] ?? null,
                ]);
                // Phase 6 TODO: 调用 FeishuBot::replyCard(chatId, orderCard) 推送给飞书群
                break;

            case 'order_updated':
                Log::channel('agent')->info('agent_notify_order_update', [
                    'store' => $storeName,
                    'order_id' => $event['order_id'] ?? null,
                    'status' => $event['status'] ?? null,
                ]);
                break;

            case 'inventory_changed':
                Log::channel('agent')->info('agent_notify_inventory_change', [
                    'store' => $storeName,
                    'product_id' => $event['product_id'] ?? null,
                ]);
                break;
        }
    }
}
