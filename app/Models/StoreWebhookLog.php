<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StoreWebhookLog extends Model
{
    public $timestamps = false;

    protected $table = 'store_webhook_logs';

    protected $fillable = [
        'store_name',
        'provider',
        'topic',
        'event_id',
        'verified',
        'processed',
        'payload_json',
        'ip',
        'received_at',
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
