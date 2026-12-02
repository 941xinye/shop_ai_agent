<?php

namespace Tests\Feature\Agent;

use App\Agent\SessionManager;
use App\Jobs\AgentChatJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AgentChatJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_executes_a_full_chat_turn_and_persists_the_answer(): void
    {
        Http::fake(function (Request $request) {
            if (isset($request['response_format'])) {
                return Http::response([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => '{"agent":"customer_service","reason":"普通咨询","sentiment":"neutral","handoff":false}',
                        ],
                    ]],
                ]);
            }

            return Http::response([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '我是异步客服'],
                ]],
            ]);
        });

        // 测试环境 QUEUE_CONNECTION=sync，dispatch 会立即执行
        AgentChatJob::dispatch('job-session', '你好');

        $messages = (new SessionManager)->getMessages('job-session');

        $this->assertSame('user', $messages[1]['role']);
        $this->assertSame('你好', $messages[1]['content']);
        $this->assertSame('assistant', $messages[2]['role']);
        $this->assertSame('我是异步客服', $messages[2]['content']);
    }
}
