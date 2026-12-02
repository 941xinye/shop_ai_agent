<?php

namespace App\Agent\Integrations;

use App\Jobs\StoreWebhookJob;
use App\Models\StoreWebhookLog;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 独立站 Webhook 统一处理入口。
 *
 * 调用方（WebhookController）收到 POST 请求后，按以下顺序：
 *   1. 提取 provider + store_name + headers + body
 *   2. 验签（按 provider 选择算法）
 *   3. 记录 StoreWebhookLog（幂等 event_id）
 *   4. 如果未处理过 → dispatch StoreWebhookJob
 *   5. 返回 200（Webhook 端不关心异步处理结果，只要快速响应）
 */
class StoreWebhookHandler
{
    public function __construct(
        private readonly StoreRegistry $registry,
    ) {}

    /**
     * 处理一个 Webhook 请求。
     *
     * @param  array<string, string>  $headers  全部请求头（含 HTTP_ 前缀的也要兼容）
     * @return array{ok: bool, processed: bool, reason?: string}
     */
    public function handle(
        string $provider,
        string $storeName,
        string $topic,
        string $rawBody,
        array $headers,
        ?string $ip = null,
    ): array {
        // 0. 站点存在性
        $site = $this->registry->find($storeName);
        if ($site === null) {
            Log::channel('agent')->warning('webhook_unknown_store', ['store_name' => $storeName]);

            return ['ok' => false, 'processed' => false, 'reason' => 'unknown_store'];
        }

        // 1. 验签
        $webhookSecret = (string) ($site['webhook_secret'] ?? '');
        $verified = $webhookSecret !== '' ? match ($provider) {
            'shopify' => WebhookVerifier::shopify($headers, $rawBody, $webhookSecret),
            'woocommerce' => WebhookVerifier::woocommerce($headers, $webhookSecret),
            default => false,
        } : true; // 没配 secret 时跳过验签（开发场景）

        // 2. 幂等 event_id
        $eventId = StoreWebhookLog::makeEventId($provider, $topic, $headers, $rawBody);
        $exists = StoreWebhookLog::where('event_id', $eventId)->first();

        if ($exists !== null) {
            return ['ok' => true, 'processed' => true, 'reason' => 'duplicate'];
        }

        // 3. 记录日志
        $payload = json_decode($rawBody, true) ?? [];

        $log = StoreWebhookLog::create([
            'store_name' => $storeName,
            'provider' => $provider,
            'topic' => $topic,
            'event_id' => $eventId,
            'verified' => $verified,
            'processed' => false,
            'payload_json' => $payload,
            'ip' => $ip,
            'received_at' => now(),
        ]);

        // 4. 验签失败只记日志，不派发队列
        if (! $verified) {
            Log::channel('agent')->warning('webhook_verify_failed', [
                'provider' => $provider,
                'store_name' => $storeName,
                'topic' => $topic,
                'event_id' => $eventId,
            ]);

            return ['ok' => true, 'processed' => false, 'reason' => 'verify_failed'];
        }

        // 5. 派发队列
        try {
            StoreWebhookJob::dispatch($log->id);

            $log->update(['processed' => true]);

            return ['ok' => true, 'processed' => true];
        } catch (Throwable $e) {
            Log::channel('agent')->error('webhook_dispatch_failed', [
                'log_id' => $log->id,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => true, 'processed' => false, 'reason' => 'dispatch_failed'];
        }
    }
}
