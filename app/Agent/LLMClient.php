<?php

namespace App\Agent;

use App\Agent\Team\TeamUsage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use RuntimeException;

class LLMClient
{
    /**
     * 调用模型。传入 $onToken 时走流式（SSE），边生成边回调；否则返回完整 message。
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<int, array<string, mixed>>  $tools
     * @param  (callable(string): void)|null  $onToken
     * @return array<string, mixed>
     */
    public function chat(array $messages, array $tools = [], ?callable $onToken = null, ?string $model = null): array
    {
        $payload = [
            'model' => $model ?: config('agent.model'),
            'messages' => $messages,
            'tools' => $tools,
            'temperature' => 0,
        ];

        if ($onToken !== null) {
            return $this->streamChat($payload, $onToken);
        }

        $data = $this->send($payload);
        $message = $data['choices'][0]['message'] ?? null;

        if (! is_array($message)) {
            throw new RuntimeException('模型返回结构异常：'.json_encode($data, JSON_UNESCAPED_UNICODE));
        }

        return $message;
    }

    /**
     * 让模型输出符合指定 JSON Schema 的结构化结果。
     *
     * 这里用 response_format=json_object，并把 Schema 写进 system 提示：
     * DeepSeek / 豆包等多数 OpenAI 兼容接口暂不支持 json_schema，这样换模型不用改代码。
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function chatStructured(array $messages, array $schema, ?string $model = null): array
    {
        array_unshift($messages, [
            'role' => 'system',
            'content' => '你必须只输出一个 JSON 对象，且完全符合下面的 JSON Schema。不要输出 Markdown 代码块或任何额外文字。Schema：'
                .json_encode($schema, JSON_UNESCAPED_UNICODE),
        ]);

        $model = $model ?: config('agent.model');
        $call = TeamUsage::start($model);
        $data = $this->send([
            'model' => $model,
            'messages' => $messages,
            'temperature' => 0,
            'response_format' => ['type' => 'json_object'],
        ]);
        if ($call !== null) {
            TeamUsage::finish($call, $model, is_array($data['usage'] ?? null) ? $data['usage'] : []);
        }

        $content = trim((string) ($data['choices'][0]['message']['content'] ?? ''));

        if ($content === '') {
            throw new RuntimeException('模型返回空结构化结果：'.json_encode($data, JSON_UNESCAPED_UNICODE));
        }

        try {
            $result = json_decode($this->stripCodeFence($content), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('结构化输出解析失败：'.$e->getMessage().'，原始内容：'.$content);
        }

        if (! is_array($result)) {
            throw new RuntimeException('结构化输出不是 JSON 对象：'.$content);
        }

        return $result;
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

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function send(array $payload): array
    {
        $startedAt = microtime(true);

        $response = Http::withToken(config('agent.api_key'))
            ->timeout(config('agent.timeout'))
            ->acceptJson()
            ->post($this->endpoint(), $payload);

        if ($response->failed()) {
            $this->logFailure($payload, $response->status(), $response->body(), $startedAt);

            throw new RuntimeException('模型调用失败：'.$response->status().' '.$response->body());
        }

        $data = $response->json();

        if (! is_array($data) || empty($data['choices'])) {
            $this->logFailure($payload, $response->status(), $response->body(), $startedAt);

            throw new RuntimeException('模型返回空 choices：'.$response->body());
        }

        // 记录 token 用量，便于评估成本和上下文压缩效果
        $this->logUsage($payload, $data, $startedAt);

        return $data;
    }

    /**
     * 读取 SSE 流，把每个 content 片段回调出去，同时把分片下发的 tool_calls 拼回完整结构。
     *
     * @param  array<string, mixed>  $payload
     * @param  callable(string): void  $onToken
     * @return array<string, mixed>
     */
    private function streamChat(array $payload, callable $onToken): array
    {
        $startedAt = microtime(true);

        $response = Http::withToken(config('agent.api_key'))
            // 流式不设总超时，改为「多久没收到新数据就断开」，避免长回答被总时长截断
            ->timeout(0)
            ->acceptJson()
            ->withOptions(['stream' => true, 'read_timeout' => config('agent.timeout')])
            ->post($this->endpoint(), [...$payload, 'stream' => true]);

        if ($response->failed()) {
            $this->logFailure($payload, $response->status(), $response->body(), $startedAt, true);

            throw new RuntimeException('模型调用失败：'.$response->status().' '.$response->body());
        }

        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $content = '';
        $toolCalls = [];
        $done = false;

        while (! $body->eof() && ! $done) {
            $buffer .= $body->read(1024);

            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $newline));
                $buffer = substr($buffer, $newline + 1);

                // [DONE] 之后不会再有有效数据，停止读取
                if ($this->consumeStreamLine($line, $content, $toolCalls, $onToken)) {
                    $done = true;
                    break;
                }
            }
        }

        // 最后一行可能没有换行符，补一次解析
        if (! $done && trim($buffer) !== '') {
            $this->consumeStreamLine(trim($buffer), $content, $toolCalls, $onToken);
        }

        // 流式响应通常不带 usage，这里记录耗时和输出规模，用量以非流式调用为准
        Log::channel('agent')->info('llm_call', [
            'model' => $payload['model'] ?? null,
            'stream' => true,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'content_chars' => mb_strlen($content),
            'tool_calls' => count($toolCalls),
        ]);

        return $this->buildStreamedMessage($content, $toolCalls);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $data
     */
    private function logUsage(array $payload, array $data, float $startedAt): void
    {
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];

        Log::channel('agent')->info('llm_call', [
            'model' => $payload['model'] ?? null,
            'stream' => false,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'prompt_tokens' => $usage['prompt_tokens'] ?? null,
            'completion_tokens' => $usage['completion_tokens'] ?? null,
            'total_tokens' => $usage['total_tokens'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function logFailure(array $payload, int $status, string $body, float $startedAt, bool $stream = false): void
    {
        Log::channel('agent')->error('llm_call_failed', [
            'model' => $payload['model'] ?? null,
            'stream' => $stream,
            'status' => $status,
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'body' => mb_substr($body, 0, 500),
        ]);
    }

    /**
     * 解析一行 SSE 数据。返回 true 表示收到 [DONE]。
     *
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @param  callable(string): void  $onToken
     */
    private function consumeStreamLine(string $line, string &$content, array &$toolCalls, callable $onToken): bool
    {
        if (! str_starts_with($line, 'data:')) {
            return false;
        }

        $payload = trim(substr($line, 5));

        if ($payload === '') {
            return false;
        }

        if ($payload === '[DONE]') {
            return true;
        }

        $data = json_decode($payload, true);
        $delta = is_array($data) ? ($data['choices'][0]['delta'] ?? []) : [];

        if (isset($delta['content']) && $delta['content'] !== '') {
            $content .= $delta['content'];
            $onToken($delta['content']);
        }

        foreach ($delta['tool_calls'] ?? [] as $toolCall) {
            $index = $toolCall['index'] ?? 0;
            $toolCalls[$index] ??= ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];

            if (! empty($toolCall['id'])) {
                $toolCalls[$index]['id'] = $toolCall['id'];
            }

            $toolCalls[$index]['function']['name'] .= $toolCall['function']['name'] ?? '';
            $toolCalls[$index]['function']['arguments'] .= $toolCall['function']['arguments'] ?? '';
        }

        return false;
    }

    /**
     * @param  array<int, array<string, mixed>>  $toolCalls
     * @return array<string, mixed>
     */
    private function buildStreamedMessage(string $content, array $toolCalls): array
    {
        $message = ['role' => 'assistant', 'content' => $content !== '' ? $content : null];

        if ($toolCalls !== []) {
            $message['tool_calls'] = array_values($toolCalls);
        }

        return $message;
    }

    private function stripCodeFence(string $content): string
    {
        if (! str_starts_with($content, '```')) {
            return $content;
        }

        $content = preg_replace('/^```[a-zA-Z]*\s*/', '', $content) ?? $content;
        $content = preg_replace('/\s*```$/', '', $content) ?? $content;

        return trim($content);
    }

    private function endpoint(): string
    {
        return rtrim(config('agent.base_url'), '/').'/chat/completions';
    }
}
