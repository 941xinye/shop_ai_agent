<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 店铺 Webhook 原始事件日志模型。
 *
 * 对应表 store_webhook_logs，按收到的顺序落库每条 Webhook 原始报文，供异步任务消费与追查。
 * 不使用 Eloquent 自动时间戳，received_at 由写入方赋值；event_id 用于事件去重（幂等）。
 */
class StoreWebhookLog extends Model
{
    // 关闭自动时间戳，received_at 手动写入
    public $timestamps = false;

    protected $table = 'store_webhook_logs';

    protected $fillable = [
        'store_name',   // 店铺标识
        'provider',     // 来源平台：shopify / woocommerce
        'topic',        // 事件主题（如 orders/create）
        'event_id',     // 事件唯一 ID（用于幂等去重），生成规则见 makeEventId()
        'verified',     // 签名校验是否通过
        'route_hash',
        'dispatched_at',
        'processed',    // 是否已被 StoreWebhookJob 消费处理
        'payload_json', // 原始请求体（JSON 解码后的数组）
        'ip',           // 来源 IP
        'received_at',  // 接收时间（手动写入）
    ];

    protected function casts(): array
    {
        return [
            'verified' => 'boolean',
            'processed' => 'boolean',
            'payload_json' => 'array',
            'received_at' => 'datetime',
        ];
    }

    public static function makeEventId(string $store, string $provider, string $origin, string $topic, array $headers, string $rawBody): string
    {
        $id = $provider === 'shopify' ? ($headers['x-shopify-event-id'] ?? $headers['x-shopify-webhook-id'] ?? '')
            : ($headers['x-wc-webhook-delivery-id'] ?? '');

        // WooCommerce can reuse the same delivery ID for all events of a hook within one second.
        if ($provider === 'woocommerce' && $id) {
            $id = [$id, hash('sha256', $rawBody)];
        }

        return hash('sha256', serialize([$store, $provider, rtrim($origin, '/'), $topic, $id ?: hash('sha256', $rawBody)]));
    }
}
