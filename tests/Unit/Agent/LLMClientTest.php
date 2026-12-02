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
}
