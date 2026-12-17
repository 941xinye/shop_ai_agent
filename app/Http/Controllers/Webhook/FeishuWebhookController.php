<?php

namespace App\Http\Controllers\Webhook;

use App\Agent\Integrations\FeishuBot;
use App\Agent\Integrations\FeishuEventDecryptor;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;
use Throwable;

/**
 * 飞书事件回调入口。
 *
 * 处理顺序：签名校验 -> 解密 -> URL 验证 / token 校验 -> 交给 FeishuBot。
 * 所有耗时逻辑都在队列里，这里只做轻量解析并立即返回 200。
 */
class FeishuWebhookController extends Controller
{
    /**
     * 飞书事件回调主入口。
     *
     * 依次执行：模式校验 -> 签名校验与解密 -> URL 验证回显 -> token 校验 -> 交给 FeishuBot 入队处理。
     * 耗时逻辑全部异步，这里只做轻量解析并立即返回。
     *
     * @param  Request  $request  原始回调请求
     * @param  FeishuEventDecryptor  $decryptor  签名校验与事件解密
     * @param  FeishuBot  $bot  事件分发处理器
     * @return JsonResponse 正常 200；签名/JSON/解密失败 4xx；非 webhook 模式 abort 404
     */
    public function __invoke(Request $request, FeishuEventDecryptor $decryptor, FeishuBot $bot): JsonResponse
    {
        $this->abortUnlessWebhookMode();

        $payload = $this->resolvePayload($request, $decryptor);

        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        // 配置事件订阅时飞书先发一次 URL 验证请求，原样回显 challenge
        if (($payload['type'] ?? '') === 'url_verification') {
            return response()->json(['challenge' => $payload['challenge'] ?? '']);
        }

        if (! $this->tokenValid($payload)) {
            return response()->json(['code' => 403, 'msg' => 'invalid verification token'], 403);
        }

        // Local development's optional verification must not authorize store alert commands.
        if ($bot->isStoreAlertCommand($payload) && ! $this->authenticatedCallback($request, $decryptor)) {
            return response()->json(['code' => 403, 'msg' => 'store alert authentication required'], 403);
        }

        $bot->handleIncoming($payload);

        return response()->json(['code' => 0]);
    }

    /**
     * 卡片按钮回调。
     *
     * 复用模式校验、解密与 token 校验，之后把动作交给 FeishuBot 处理并回传卡片更新结果。
     */
    public function card(Request $request, FeishuEventDecryptor $decryptor, FeishuBot $bot): JsonResponse
    {
        $this->abortUnlessWebhookMode();

        $payload = $this->resolvePayload($request, $decryptor);

        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        if (! $this->tokenValid($payload)) {
            return response()->json(['code' => 403, 'msg' => 'invalid verification token'], 403);
        }

        // Never apply the development token exemption to store mutations.
        $action = $payload['event']['action']['value']['action'] ?? null;
        if (is_string($action) && str_starts_with($action, 'listing_')) {
            if (! $this->authenticatedCallback($request, $decryptor)) {
                return response()->json(['code' => 403, 'msg' => 'listing callback authentication required'], 403);
            }
        }

        return response()->json($bot->handleCardAction($payload));
    }

    private function authenticatedCallback(Request $request, FeishuEventDecryptor $decryptor): bool
    {
        return trim((string) config('services.feishu.verification_token')) !== ''
            && (! $decryptor->hasEncryptKey() || trim((string) $request->header('X-Lark-Signature')) !== '');
    }

    /**
     * 非 webhook 模式直接 404；配置值非法时额外记录告警，避免静默双禁用。
     */
    private function abortUnlessWebhookMode(): void
    {
        $mode = config('services.feishu.event_mode');

        if ($mode === 'webhook') {
            return;
        }

        if (! in_array($mode, ['webhook', 'websocket'], true)) {
            Log::channel('agent')->warning('feishu_invalid_event_mode', [
                'mode' => $mode,
            ]);
        }

        abort(404);
    }

    /**
     * 解出事件 payload；失败时直接返回错误响应。
     *
     * @return array<string, mixed>|JsonResponse
     */
    private function resolvePayload(Request $request, FeishuEventDecryptor $decryptor): array|JsonResponse
    {
        $rawBody = $request->getContent();

        // 配置 Encrypt Key 后飞书会给签名，存在就校验，防止伪造回调
        $signature = (string) $request->header('X-Lark-Signature', '');
        $timestamp = (string) $request->header('X-Lark-Request-Timestamp', '');
        $nonce = (string) $request->header('X-Lark-Request-Nonce', '');

        if ($signature !== '' && ! $decryptor->verifySignature($timestamp, $nonce, $rawBody, $signature)) {
            Log::channel('agent')->warning('feishu_signature_invalid');

            return response()->json(['code' => 403, 'msg' => 'invalid signature'], 403);
        }

        try {
            $data = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return response()->json(['code' => 400, 'msg' => 'invalid json'], 400);
        }

        if (! is_array($data)) {
            return response()->json(['code' => 400, 'msg' => 'invalid payload'], 400);
        }

        try {
            return $decryptor->decrypt($data);
        } catch (Throwable $e) {
            Log::channel('agent')->error('feishu_decrypt_failed', ['error' => $e->getMessage()]);

            return response()->json(['code' => 400, 'msg' => 'decrypt failed'], 400);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function tokenValid(array $payload): bool
    {
        $expected = (string) config('services.feishu.verification_token', '');

        // 本地开发可以不配 verification token
        if ($expected === '') {
            return true;
        }

        $token = $payload['header']['token'] ?? $payload['token'] ?? null;

        return is_string($token) && hash_equals($expected, $token);
    }
}
