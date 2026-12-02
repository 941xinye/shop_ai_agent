<?php

namespace Tests\Feature\Agent;

use App\Jobs\AgentChatJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AgentChatApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_chat_returns_answer_and_persists_history(): void
    {
        $this->fakeLlm();

        $response = $this->postJson('/api/agent/chat', ['message' => '你好']);

        $response->assertOk()
            ->assertJson([
                'status' => 'completed',
                'answer' => '您好，有什么可以帮您？',
            ]);

        $sessionId = $response->json('session_id');

        // 另起一个请求读取历史，等价于 App 重启后继续对话
        $this->getJson("/api/agent/session/{$sessionId}")
            ->assertOk()
            ->assertJsonPath('session_id', $sessionId)
            ->assertJsonPath('messages.0.role', 'system')
            ->assertJsonPath('messages.1.content', '你好')
            ->assertJsonPath('messages.2.content', '您好，有什么可以帮您？');
    }

    public function test_async_chat_dispatches_job_and_returns_accepted(): void
    {
        Queue::fake();

        $this->postJson('/api/agent/chat', [
            'message' => '你好',
            'session_id' => 'api-async',
            'async' => true,
        ])
            ->assertStatus(202)
            ->assertJson([
                'session_id' => 'api-async',
                'status' => 'queued',
            ]);

        Queue::assertPushed(
            AgentChatJob::class,
            fn (AgentChatJob $job): bool => $job->sessionId === 'api-async' && $job->input === '你好',
        );
    }

    public function test_chat_validates_required_message(): void
    {
        $this->postJson('/api/agent/chat', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('message');
    }

    public function test_show_returns_not_found_for_unknown_session(): void
    {
        $this->getJson('/api/agent/session/unknown-session')
            ->assertNotFound();
    }

    public function test_destroy_clears_session_history(): void
    {
        $this->fakeLlm();

        $sessionId = $this->postJson('/api/agent/chat', ['message' => '你好'])
            ->json('session_id');

        $this->deleteJson("/api/agent/session/{$sessionId}")
            ->assertNoContent();

        $this->getJson("/api/agent/session/{$sessionId}")
            ->assertOk()
            ->assertJsonCount(0, 'messages');
    }

    private function fakeLlm(): void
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
                    'message' => ['role' => 'assistant', 'content' => '您好，有什么可以帮您？'],
                ]],
                'usage' => [
                    'prompt_tokens' => 10,
                    'completion_tokens' => 5,
                    'total_tokens' => 15,
                ],
            ]);
        });
    }
}
