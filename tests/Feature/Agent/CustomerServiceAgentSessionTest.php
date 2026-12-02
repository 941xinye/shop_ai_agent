<?php

namespace Tests\Feature\Agent;

use App\Agent\ContextCompressor;
use App\Agent\CustomerServiceAgent;
use App\Agent\LLMClient;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;
use Tests\TestCase;

class CustomerServiceAgentSessionTest extends TestCase
{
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
}
