<?php

namespace Tests\Feature\Agent;

use App\Agent\ContextCompressor;
use App\Agent\CustomerServiceAgent;
use App\Agent\LLMClient;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

class CustomerServiceAgentSummarizeTest extends TestCase
{
    use RefreshDatabase;

    public function test_summarize_strategy_is_used_and_recent_rounds_are_kept(): void
    {
        Cache::flush();
        config()->set('agent.compress_after_rounds', 20);
        config()->set('agent.keep_rounds', 6);
        config()->set('agent.compression_strategy', 'summarize');

        $sessions = new SessionManager;
        $sessions->append('summarize-session', ['role' => 'system', 'content' => '系统提示']);

        foreach (range(1, 19) as $round) {
            $sessions->append('summarize-session', ['role' => 'user', 'content' => "第{$round}轮"]);
            $sessions->append('summarize-session', ['role' => 'assistant', 'content' => "回答{$round}"]);
        }

        $olderHistory = [];

        foreach (range(1, 14) as $round) {
            $olderHistory[] = ['role' => 'user', 'content' => "第{$round}轮"];
            $olderHistory[] = ['role' => 'assistant', 'content' => "回答{$round}"];
        }

        $capturedMessages = null;
        $llm = Mockery::mock(LLMClient::class);
        $llm->shouldReceive('summarize')
            ->once()
            ->with(json_encode($olderHistory, JSON_UNESCAPED_UNICODE))
            ->andReturn('用户历史摘要');
        $llm->shouldReceive('chat')
            ->once()
            ->andReturnUsing(function (array $messages) use (&$capturedMessages): array {
                $capturedMessages = $messages;

                return ['role' => 'assistant', 'content' => '回答20'];
            });

        $agent = new CustomerServiceAgent($sessions, new ContextCompressor, new ToolRegistry, $llm);
        $this->assertSame('回答20', $agent->chat('summarize-session', '第20轮', null, true));

        $this->assertCount(13, $capturedMessages);
        $this->assertSame('系统提示', $capturedMessages[0]['content']);
        $this->assertSame('此前对话摘要：用户历史摘要', $capturedMessages[1]['content']);
        $this->assertSame('第15轮', $capturedMessages[2]['content']);
        $this->assertSame('第20轮', $capturedMessages[12]['content']);
        $this->assertCount(14, $sessions->getMessages('summarize-session'));
    }
}
