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
use Tests\TestCase;

class CustomerServiceAgentCompressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_twentieth_round_is_truncated_to_the_configured_budget(): void
    {
        Cache::flush();
        config()->set('agent.compress_after_rounds', 20);
        config()->set('agent.keep_rounds', 6);

        $sessions = new SessionManager;
        $sessions->append('long-session', ['role' => 'system', 'content' => '系统提示']);

        foreach (range(1, 19) as $round) {
            $sessions->append('long-session', ['role' => 'user', 'content' => "第{$round}轮"]);
            $sessions->append('long-session', ['role' => 'assistant', 'content' => "回答{$round}"]);
        }

        $requestMessages = null;
        Http::fake(function (Request $request) use (&$requestMessages) {
            $requestMessages = $request->data()['messages'];

            return Http::response([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '回答20'],
                ]],
            ]);
        });

        $agent = new CustomerServiceAgent($sessions, new ContextCompressor, new ToolRegistry, new LLMClient);
        $agent->chat('long-session', '第20轮', null, true);

        $this->assertCount(12, $requestMessages);
        $this->assertSame('系统提示', $requestMessages[0]['content']);
        $this->assertSame('第15轮', $requestMessages[1]['content']);
        $this->assertSame('第20轮', $requestMessages[11]['content']);
        $this->assertCount(13, $sessions->getMessages('long-session'));
    }
}
