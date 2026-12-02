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

    /**
     * 生成事件唯一 ID。
     * - Shopify 自带 X-Shopify-Webhook-Id，直接用
     * - WooCommerce 没内置 ID，用 provider + topic + payload 指纹兜底
     */
    public static function makeEventId(string $provider, string $topic, array $headers, string $rawBody): string
    {
        // Shopify
        if (isset($headers['x-shopify-webhook-id'])) {
            return 'shopify_'.$headers['x-shopify-webhook-id'];
        }

        // WooCommerce 兜底：topic + payload hash
        return $provider.'_'.$topic.'_'.sha1($rawBody);
    }
}
