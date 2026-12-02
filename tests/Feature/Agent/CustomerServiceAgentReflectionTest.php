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

class CustomerServiceAgentReflectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config()->set('agent.reflection_enabled', true);
    }

    public function test_tool_errors_carry_a_reflection_hint_so_the_model_can_recover(): void
    {
        $requests = [];
        Http::fake($this->failingToolFake($requests));

        $agent = new CustomerServiceAgent(
            new SessionManager,
            new ContextCompressor,
            new ToolRegistry([$this->brokenTool()]),
            new LLMClient,
        );

        $answer = $agent->chat('reflection-session', '查一下');

        $toolMessage = $this->lastToolMessage($requests[1]);

        $this->assertSame('抱歉，暂时查不到，请稍后再试。', $answer);
        $this->assertSame('服务暂时不可用', $toolMessage['error']);
        $this->assertArrayHasKey('reflection', $toolMessage);
        $this->assertStringContainsString('换参数重试', $toolMessage['reflection']);
    }

    public function test_reflection_hint_can_be_disabled(): void
    {
        config()->set('agent.reflection_enabled', false);

        $requests = [];
        Http::fake($this->failingToolFake($requests));

        $agent = new CustomerServiceAgent(
            new SessionManager,
            new ContextCompressor,
            new ToolRegistry([$this->brokenTool()]),
            new LLMClient,
        );

        $agent->chat('reflection-disabled', '查一下');

        $this->assertArrayNotHasKey('reflection', $this->lastToolMessage($requests[1]));
    }

    /**
     * @param  array<int, array<string, mixed>>  $requests
     */
    private function failingToolFake(array &$requests): callable
    {
        return function (Request $request) use (&$requests) {
            $requests[] = $request->data();

            if (count($requests) === 1) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call-1',
                        'type' => 'function',
                        'function' => ['name' => 'broken_tool', 'arguments' => '{}'],
                    ]],
                ]]]]);
            }

            return Http::response(['choices' => [['message' => [
                'role' => 'assistant',
                'content' => '抱歉，暂时查不到，请稍后再试。',
            ]]]]);
        };
    }

    private function brokenTool(): ToolInterface
    {
        return new class implements ToolInterface
        {
            public function name(): string
            {
                return 'broken_tool';
            }

            public function description(): string
            {
                return '总是失败的工具';
            }

            public function parameters(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): array
            {
                return ['error' => '服务暂时不可用'];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function lastToolMessage(array $request): array
    {
        $messages = $request['messages'];

        return json_decode($messages[array_key_last($messages)]['content'], true);
    }
}
