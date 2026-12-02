<?php

namespace Tests\Feature\Agent;

use App\Agent\ContextCompressor;
use App\Agent\CustomerServiceAgent;
use App\Agent\LLMClient;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class CustomerServiceAgentLLMTest extends TestCase
{
    use RefreshDatabase;

    public function test_agent_delegates_model_calls_to_the_injected_llm_client(): void
    {
        Cache::flush();

        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('chat')
            ->once()
            ->andReturn(['role' => 'assistant', 'content' => '来自注入的 LLMClient']);

        Http::fake(['*' => Http::response([
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => '来自 Agent 内部的 HTTP 调用'],
            ]],
        ])]);

        $agent = new CustomerServiceAgent(
            new SessionManager,
            new ContextCompressor,
            new ToolRegistry,
            $llm,
        );

        $this->assertSame(
            '来自注入的 LLMClient',
            $agent->chat('llm-session', '你好'),
        );
    }
}
