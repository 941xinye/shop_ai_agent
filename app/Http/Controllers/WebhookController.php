<?php

namespace App\Http\Controllers;

use App\Agent\Integrations\StoreWebhookHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * 独立站 Webhook 入口。
 *
 * 路由模式：POST /api/webhook/{provider}/{storeName}
 *   - provider: shopify | woocommerce
 *   - storeName: 对应 services.php 里 sites[].name
 *
 * 设计原则：
 *   - 3 秒内返回 200（Webhook 端不关心异步结果，重发靠 event_id 幂等处理）
 *   - 回调落库失败返回 503，允许平台重试。落库后由本地队列恢复。
 *   - 验签失败返回 200，仅记录站点标识，不接收未验证的正文。
 */
class WebhookController extends Controller
{
    public function __construct(
        private readonly StoreWebhookHandler $handler,
    ) {}

    /**
     * 处理独立站 Webhook 回调。
     *
     * 提取 topic 与请求头后交给 StoreWebhookHandler 统一验签、幂等与入队；
     *
     * @param  Request  $request  原始请求
     * @param  string  $provider  平台标识：shopify | woocommerce
     * @param  string  $storeName  站点名称，对应 services.php sites[].name
     * @return JsonResponse 已接收 200；未匹配站点 404；内部异常 503
     */
    public function __invoke(Request $request, string $provider, string $storeName): JsonResponse
    {
        try {
            // 1. 提取 topic header
            $topic = match ($provider) {
                'shopify' => $request->header('X-Shopify-Topic') ?? '',
                'woocommerce' => $request->header('X-Wc-Webhook-Topic') ?? '',
                default => '',
            };

            $rawBody = (string) $request->getContent();

            // 2. 归一化 header 到小写 key（WebhookVerifier 用小写匹配）
            $headers = [];
            foreach ($request->headers->all() as $key => $values) {
                $headers[strtolower($key)] = is_array($values) ? $values[0] : $values;
            }

            // 3. 统一处理
            $result = $this->handler->handle(
                provider: $provider,
                storeName: $storeName,
                topic: $topic,
                rawBody: $rawBody,
                headers: $headers,
                ip: $request->ip(),
            );

            $status = ($result['ok'] ?? false) ? 200 : 404;

            return response()->json([
                'ok' => $result['ok'] ?? true,
                'processed' => $result['processed'] ?? false,
                'reason' => $result['reason'] ?? null,
            ], $status);

        } catch (\Throwable $e) {
            Log::channel('agent')->error('webhook_controller_exception', [
                'provider' => $provider,
                'store_name' => $storeName,
                'error' => $e::class,
            ]);

            return response()->json(['ok' => false, 'processed' => false, 'reason' => 'exception'], 503);
        }
    }
}
