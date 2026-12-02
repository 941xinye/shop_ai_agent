<?php

namespace App\Agent;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class LLMClient
{
    public function chat(array $messages, array $tools = [], ?callable $stream = null): array
    {
        // 流式回调将在 Phase 2 接入，本阶段仍使用完整的 chat/completions 响应。
        $response = Http::withToken(config('agent.api_key'))
            ->timeout(config('agent.timeout'))
            ->acceptJson()
            ->post(rtrim(config('agent.base_url'), '/').'/chat/completions', [
                'model' => config('agent.model'),
                'messages' => $messages,
                'tools' => $tools,
                'temperature' => 0,
            ]);

        if ($response->failed()) {
            throw new RuntimeException('模型调用失败：'.$response->status().' '.$response->body());
        }

        $data = $response->json();

        if (empty($data['choices'])) {
            throw new RuntimeException('模型返回空 choices：'.$response->body());
        }

        $message = $data['choices'][0]['message'] ?? null;

        if ($message === null) {
            throw new RuntimeException('模型返回结构异常：'.json_encode($data, JSON_UNESCAPED_UNICODE));
        }

        return $message;
    }

    public function summarize(string $text): string
    {
        $message = $this->chat([
            [
                'role' => 'system',
                'content' => '请用简洁中文总结对话历史，保留用户偏好、关键事实、订单号和未解决事项。',
            ],
            ['role' => 'user', 'content' => $text],
        ]);
        $summary = trim((string) ($message['content'] ?? ''));

        if ($summary === '') {
            throw new RuntimeException('模型返回空摘要。');
        }

        return $summary;
    }
}
