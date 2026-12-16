<?php

namespace App\Agent\Integrations;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * 飞书开放平台客户端。
 *
 * 只做两件事：
 * 1. 用 app_id / app_secret 换 tenant_access_token，并缓存到过期前（飞书给 2 小时）
 * 2. 调用消息接口回复文本 / 卡片
 *
 * 业务逻辑（收消息、路由、会话）放在 FeishuBot 和队列任务里，这里保持薄封装。
 */
class FeishuClient
{
    private const TOKEN_CACHE_KEY = 'feishu:tenant_access_token';

    private readonly string $appId;

    private readonly string $appSecret;

    private readonly string $baseUrl;

    private readonly int $timeout;

    private ?string $tokenStore = null;

    public function withTokenStore(string $store): static
    {
        $client = clone $this;
        $client->tokenStore = $store;

        return $client;
    }

    public function __construct(
        ?string $appId = null,
        ?string $appSecret = null,
        ?string $baseUrl = null,
        ?int $timeout = null,
    ) {
        $this->appId = $appId ?? (string) config('services.feishu.app_id');
        $this->appSecret = $appSecret ?? (string) config('services.feishu.app_secret');
        $this->baseUrl = rtrim($baseUrl ?? (string) config('services.feishu.base_url', 'https://open.feishu.cn'), '/');
        $this->timeout = $timeout ?? (int) config('services.feishu.timeout', 10);
    }

    /**
     * 获取 tenant_access_token。
     *
     * 飞书返回有效期 7200 秒，这里提前 5 分钟过期，避免临界时刻拿着失效 token 调接口。
     */
    public function getTenantAccessToken(): string
    {
        $key = $this->tokenStore === null ? self::TOKEN_CACHE_KEY : self::TOKEN_CACHE_KEY.':'.hash('sha256', $this->appId.'|'.$this->baseUrl);

        return (string) Cache::store($this->tokenStore)->remember($key, now()->addMinutes(115), function (): string {
            $response = Http::timeout($this->timeout)
                ->acceptJson()
                ->post($this->baseUrl.'/open-apis/auth/v3/tenant_access_token/internal', [
                    'app_id' => $this->appId,
                    'app_secret' => $this->appSecret,
                ]);

            $data = $this->decode($response, '获取 tenant_access_token');
            $token = (string) ($data['tenant_access_token'] ?? '');

            if ($token === '') {
                throw new RuntimeException('飞书返回的 tenant_access_token 为空');
            }

            return $token;
        });
    }

    /**
     * 回复某条消息（文本）。
     *
     * @return array<string, mixed>
     */
    public function replyText(string $messageId, string $text): array
    {
        return $this->reply($messageId, 'text', ['text' => $text]);
    }

    /**
     * 回复某条消息（卡片）。
     *
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    public function replyCard(string $messageId, array $card): array
    {
        return $this->reply($messageId, 'interactive', $card);
    }

    /**
     * 向会话发送文本（主动推送，不依赖某条消息）。
     *
     * @return array<string, mixed>
     */
    public function sendText(string $chatId, string $text): array
    {
        return $this->send($chatId, 'text', ['text' => $text]);
    }

    /**
     * 向会话发送卡片。
     *
     * @param  array<string, mixed>  $card
     * @return array<string, mixed>
     */
    public function sendCard(string $chatId, array $card, ?string $uuid = null): array
    {
        return $this->send($chatId, 'interactive', $card, $uuid);
    }

    public function updateCard(string $messageId, array $card): array
    {
        $path = '/open-apis/im/v1/messages/'.rawurlencode($messageId);
        $response = Http::withToken($this->getTenantAccessToken())->timeout($this->timeout)->acceptJson()
            ->patch($this->baseUrl.$path, ['content' => json_encode($card, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);

        return $this->decode($response, $path);
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function reply(string $messageId, string $msgType, array $content): array
    {
        return $this->post("/open-apis/im/v1/messages/{$messageId}/reply", [
            'msg_type' => $msgType,
            'content' => json_encode($content, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function send(string $chatId, string $msgType, array $content, ?string $uuid = null): array
    {
        return $this->post('/open-apis/im/v1/messages?receive_id_type=chat_id', [
            'receive_id' => $chatId,
            ...($uuid === null ? [] : ['uuid' => $uuid]),
            'msg_type' => $msgType,
            'content' => json_encode($content, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        $response = Http::withToken($this->getTenantAccessToken())
            ->timeout($this->timeout)
            ->acceptJson()
            ->post($this->baseUrl.$path, $payload);

        return $this->decode($response, $path);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response, string $action): array
    {
        if ($response->failed()) {
            Log::channel('agent')->error('feishu_api_failed', [
                'action' => $action,
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 500),
            ]);

            throw new RuntimeException("飞书接口请求失败：{$action} HTTP {$response->status()}");
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new RuntimeException("飞书接口返回结构异常：{$action}");
        }

        $code = (int) ($data['code'] ?? 0);

        if ($code !== 0) {
            Log::channel('agent')->error('feishu_api_error', [
                'action' => $action,
                'code' => $code,
                'msg' => $data['msg'] ?? null,
            ]);

            throw new RuntimeException("飞书接口返回错误：{$action} code={$code} msg=".($data['msg'] ?? 'unknown'));
        }

        return $data;
    }
}
