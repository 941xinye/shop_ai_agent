<?php

namespace Tests\Feature\Agent;

use App\Agent\ContextCompressor;
use App\Agent\CustomerServiceAgent;
use App\Agent\Integrations\CurrentStoreManager;
use App\Agent\Integrations\StoreRegistry;
use App\Agent\LLMClient;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use App\Agent\Tools\QueryOrderTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerServiceAgentStreamTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        // 提前为测试 session 选中默认站点
        $storeManager = new CurrentStoreManager(new StoreRegistry);
        $storeManager->set('stream-session', 'default');
    }

    public function test_streaming_chat_emits_tokens_runs_tools_and_returns_final_answer(): void
    {
        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request->data();

            if (count($requests) === 1) {
                return Http::response($this->sse([
                    ['choices' => [['delta' => ['tool_calls' => [[
                        'index' => 0,
                        'id' => 'call-1',
                        'function' => ['name' => 'query_order', 'arguments' => '{"order_id":"A1001"}'],
                    ]]]]]],
                ]));
            }

            return Http::response($this->sse([
                ['choices' => [['delta' => ['content' => '订单 A1001']]]],
                ['choices' => [['delta' => ['content' => ' 已发货']]]],
            ]));
        });

        $tokens = [];
        $toolCalls = [];

        $storeManager = new CurrentStoreManager(new StoreRegistry);

        $agent = new CustomerServiceAgent(
            new SessionManager,
            new ContextCompressor,
            new ToolRegistry([new QueryOrderTool($storeManager)]),
            new LLMClient,
        );

        $answer = $agent->chatStream(
            'stream-session',
            'A1001 到哪了',
            function (string $chunk) use (&$tokens): void {
                $tokens[] = $chunk;
            },
            function (string $name, string $arguments, array $result) use (&$toolCalls): void {
                $toolCalls[] = [$name, $arguments, $result];
            },
        );

        $this->assertSame(['订单 A1001', ' 已发货'], $tokens);
        $this->assertSame('订单 A1001 已发货', $answer);
        $this->assertSame('query_order', $toolCalls[0][0]);
        $this->assertSame('已发货', $toolCalls[0][2]['status']);
        $this->assertTrue($requests[0]['stream']);
        $this->assertTrue($requests[1]['stream']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     */
    private function sse(array $events): string
    {
        $lines = array_map(fn (array $event): string => 'data: '.json_encode($event), $events);
        $lines[] = 'data: [DONE]';

        return implode("\n\n", $lines)."\n\n";
    }
}
