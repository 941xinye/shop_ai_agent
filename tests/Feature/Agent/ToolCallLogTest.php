<?php

namespace Tests\Feature\Agent;

use App\Agent\ContextCompressor;
use App\Agent\CustomerServiceAgent;
use App\Agent\LLMClient;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use App\Agent\Tools\QueryOrderTool;
use App\Models\ToolCallLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ToolCallLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_tool_call_is_logged_with_arguments_result_and_duration(): void
    {
        $calls = 0;

        Http::fake(function (Request $request) use (&$calls) {
            $calls++;

            if ($calls === 1) {
                return Http::response([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call-1',
                                'type' => 'function',
                                'function' => ['name' => 'query_order', 'arguments' => '{"order_id":"A1001"}'],
                            ]],
                        ],
                    ]],
                ]);
            }

            return Http::response([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '订单已发货'],
                ]],
            ]);
        });

        $agent = new CustomerServiceAgent(
            new SessionManager,
            new ContextCompressor,
            new ToolRegistry([new QueryOrderTool]),
            new LLMClient,
        );

        $agent->chat('log-session', 'A1001 到哪了');

        $log = ToolCallLog::query()->first();

        $this->assertNotNull($log);
        $this->assertSame('log-session', $log->session_id);
        $this->assertSame('query_order', $log->tool_name);
        $this->assertSame(['order_id' => 'A1001'], $log->args_json);
        $this->assertSame('已发货', $log->result_json['status']);
        $this->assertTrue($log->success);
        $this->assertGreaterThanOrEqual(0, $log->duration_ms);
    }
}
