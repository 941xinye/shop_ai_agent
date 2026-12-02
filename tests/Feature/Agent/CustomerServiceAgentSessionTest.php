<?php

namespace Tests\Feature\Agent;

use App\Agent\ContextCompressor;
use App\Agent\CustomerServiceAgent;
use App\Agent\LLMClient;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class CustomerServiceAgentSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_chat_restores_only_the_requested_session_and_saves_final_answers(): void
    {
        if ((new ReflectionMethod(CustomerServiceAgent::class, 'chat'))->getNumberOfParameters() < 3) {
            $this->fail('Agent 尚未支持 session_id。');
        }

        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request->data();

            return Http::response([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '已记录'],
                ]],
            ]);
        });

        $agent = new CustomerServiceAgent(new SessionManager, new ContextCompressor, new ToolRegistry, new LLMClient);
        $agent->chat('user-a', '我的订单是 A1001');
        $agent->chat('user-b', '你好');
        $agent->chat('user-a', '我的订单号是什么？');

        $this->assertSame('我的订单是 A1001', $requests[0]['messages'][1]['content']);
        $this->assertSame('你好', $requests[1]['messages'][1]['content']);
        $this->assertCount(2, $requests[1]['messages']);
        $this->assertSame('我的订单是 A1001', $requests[2]['messages'][1]['content']);
        $this->assertSame('已记录', $requests[2]['messages'][2]['content']);
        $this->assertSame('我的订单号是什么？', $requests[2]['messages'][3]['content']);
    }

    public function test_it_always_uses_its_own_system_prompt_even_if_the_session_was_started_by_another_agent(): void
    {
        $sessions = new SessionManager;
        $sessions->append('mixed-session', ['role' => 'system', 'content' => '导购提示词']);
        $sessions->append('mixed-session', ['role' => 'user', 'content' => '有蓝牙耳机吗']);
        $sessions->append('mixed-session', ['role' => 'assistant', 'content' => '推荐蓝牙耳机']);

        $requestMessages = null;
        Http::fake(function (Request $request) use (&$requestMessages) {
            $requestMessages = $request->data()['messages'];

            return Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => '电子品类 30 天内可退']]],
            ]);
        });

        $agent = new CustomerServiceAgent($sessions, new ContextCompressor, new ToolRegistry, new LLMClient);
        $agent->chat('mixed-session', '那退货呢？');

        $this->assertStringContainsString('跨境电商客服助手', $requestMessages[0]['content']);
        $this->assertStringNotContainsString('导购提示词', $requestMessages[0]['content']);

        // 只替换 system prompt，历史上下文不受影响
        $this->assertContains('推荐蓝牙耳机', array_column($requestMessages, 'content'));
        $this->assertSame('那退货呢？', $requestMessages[array_key_last($requestMessages)]['content']);
    }
}
