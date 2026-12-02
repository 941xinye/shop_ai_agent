<?php

namespace Tests\Feature\Agent;

use App\Agent\ContextCompressor;
use App\Agent\CustomerServiceAgent;
use App\Agent\LLMClient;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use App\Agent\Tools\ToolInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerServiceAgentToolTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_uses_only_tools_from_the_injected_registry(): void
    {
        Cache::flush();

        $tool = new class implements ToolInterface
        {
            public function name(): string
            {
                return 'echo_message';
            }

            public function description(): string
            {
                return '原样返回消息';
            }

            public function parameters(): array
            {
                return [
                    'type' => 'object',
                    'properties' => ['message' => ['type' => 'string']],
                    'required' => ['message'],
                ];
            }

            public function execute(array $args): array
            {
                return ['message' => $args['message']];
            }
        };

        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request->data();

            if (count($requests) === 1) {
                return Http::response([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call-1',
                                'type' => 'function',
                                'function' => ['name' => 'echo_message', 'arguments' => '{"message":"你好"}'],
                            ]],
                        ],
                    ]],
                ]);
            }

            return Http::response([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '工具已执行'],
                ]],
            ]);
        });

        $sessions = new SessionManager;
        $agent = new CustomerServiceAgent($sessions, new ContextCompressor, new ToolRegistry([$tool]), new LLMClient);
        $observedResult = null;
        $answer = $agent->chat('tools-session', '测试工具', function (string $name, string $arguments, array $result) use (&$observedResult): void {
            $observedResult = $result;
        });

        $this->assertSame(['echo_message'], array_column(array_column($requests[0]['tools'], 'function'), 'name'));
        $this->assertSame(['message' => '你好'], $observedResult);
        $this->assertSame('工具已执行', $answer);
        $this->assertSame('{"message":"你好"}', $sessions->getMessages('tools-session')[3]['content']);
    }
}
