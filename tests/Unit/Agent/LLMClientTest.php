<?php

namespace Tests\Unit\Agent;

use App\Agent\LLMClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class LLMClientTest extends TestCase
{
    public function test_chat_sends_openai_compatible_payload_and_returns_the_message(): void
    {
        if (! class_exists(LLMClient::class)) {
            $this->fail('LLMClient 尚未实现。');
        }

        config()->set('agent.base_url', 'https://llm.test/v1/');
        config()->set('agent.api_key', 'test-key');
        config()->set('agent.model', 'test-model');
        config()->set('agent.timeout', 5);

        $messages = [['role' => 'user', 'content' => '你好']];
        $tools = [['type' => 'function', 'function' => ['name' => 'query_order']]];
        $responseMessage = ['role' => 'assistant', 'content' => '你好，有什么可以帮你？'];

        Http::fake([
            'https://llm.test/v1/chat/completions' => Http::response([
                'choices' => [['message' => $responseMessage]],
            ]),
        ]);

        $result = (new LLMClient)->chat($messages, $tools);

        $this->assertSame($responseMessage, $result);
        Http::assertSent(function (Request $request) use ($messages, $tools): bool {
            return $request->url() === 'https://llm.test/v1/chat/completions'
                && $request['model'] === 'test-model'
                && $request['messages'] === $messages
                && $request['tools'] === $tools
                && $request['temperature'] === 0;
        });
    }

    public function test_summarize_uses_the_chat_client_and_returns_summary_text(): void
    {
        if (! class_exists(LLMClient::class)) {
            $this->fail('LLMClient 尚未实现。');
        }

        $sentMessages = null;
        Http::fake(function (Request $request) use (&$sentMessages) {
            $sentMessages = $request['messages'];

            return Http::response([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '用户是 VIP'],
                ]],
            ]);
        });

        $summary = (new LLMClient)->summarize('历史对话 JSON');

        $this->assertSame('用户是 VIP', $summary);
        $this->assertSame('system', $sentMessages[0]['role']);
        $this->assertSame(['role' => 'user', 'content' => '历史对话 JSON'], $sentMessages[1]);
    }

    public function test_chat_reports_http_failures(): void
    {
        if (! class_exists(LLMClient::class)) {
            $this->fail('LLMClient 尚未实现。');
        }

        Http::fake(['*' => Http::response('服务不可用', 503)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('模型调用失败：503');

        (new LLMClient)->chat([['role' => 'user', 'content' => '你好']]);
    }

    public function test_chat_streams_tokens_and_accumulates_tool_call_deltas(): void
    {
        $sse = implode("\n\n", [
            'data: '.json_encode(['choices' => [['delta' => ['content' => '正在']]]]),
            'data: '.json_encode(['choices' => [['delta' => ['content' => '查询']]]]),
            'data: '.json_encode(['choices' => [['delta' => ['tool_calls' => [[
                'index' => 0,
                'id' => 'call-1',
                'function' => ['name' => 'query_order', 'arguments' => '{"order'],
            ]]]]]]),
            'data: '.json_encode(['choices' => [['delta' => ['tool_calls' => [[
                'index' => 0,
                'function' => ['arguments' => '_id":"A1001"}'],
            ]]]]]]),
            'data: [DONE]',
        ])."\n\n";

        Http::fake(['*' => Http::response($sse)]);

        $tokens = [];
        $message = (new LLMClient)->chat(
            [['role' => 'user', 'content' => '查订单']],
            [],
            function (string $chunk) use (&$tokens): void {
                $tokens[] = $chunk;
            },
        );

        $this->assertSame(['正在', '查询'], $tokens);
        $this->assertSame('正在查询', $message['content']);
        $this->assertSame('call-1', $message['tool_calls'][0]['id']);
        $this->assertSame('query_order', $message['tool_calls'][0]['function']['name']);
        $this->assertSame('{"order_id":"A1001"}', $message['tool_calls'][0]['function']['arguments']);
        Http::assertSent(fn (Request $request): bool => $request['stream'] === true);
    }

    public function test_chat_structured_requests_json_mode_and_returns_decoded_array(): void
    {
        $schema = [
            'type' => 'object',
            'properties' => ['name' => ['type' => ['string', 'null']]],
            'required' => ['name'],
        ];

        Http::fake(['*' => Http::response([
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => '{"name":"张三"}'],
            ]],
        ])]);

        $result = (new LLMClient)->chatStructured([['role' => 'user', 'content' => '提取画像']], $schema);

        $this->assertSame(['name' => '张三'], $result);
        Http::assertSent(function (Request $request) use ($schema): bool {
            return $request['response_format'] === ['type' => 'json_object']
                && str_contains($request['messages'][0]['content'], json_encode($schema, JSON_UNESCAPED_UNICODE));
        });
    }
}
