<?php

namespace Tests\Unit\Agent;

use App\Agent\SessionManager;
use App\Models\AgentSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SessionManagerTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_persists_messages_in_step_order_and_survives_a_new_instance(): void
    {
        $sessions = new SessionManager;

        $sessions->append('user-a', ['role' => 'user', 'content' => '我的订单是 A1001']);
        $sessions->append('user-a', ['role' => 'assistant', 'content' => '已记录']);

        $expected = [
            ['role' => 'user', 'content' => '我的订单是 A1001'],
            ['role' => 'assistant', 'content' => '已记录'],
        ];

        $this->assertSame($expected, $sessions->getMessages('user-a'));

        // 新实例代表 App 重启 / 另一个请求进程，历史仍然可读
        $this->assertSame($expected, (new SessionManager)->getMessages('user-a'));
    }

    public function test_it_isolates_messages_by_session_id(): void
    {
        $sessions = new SessionManager;
        $message = ['role' => 'user', 'content' => '我的订单是 A1001'];

        $this->assertSame([], $sessions->getMessages('user-a'));

        $sessions->append('user-a', $message);

        $this->assertSame([$message], $sessions->getMessages('user-a'));
        $this->assertSame([], $sessions->getMessages('user-b'));
    }

    public function test_reset_clears_only_the_requested_session(): void
    {
        $sessions = new SessionManager;
        $sessions->append('user-a', ['role' => 'user', 'content' => 'A']);
        $sessions->append('user-b', ['role' => 'user', 'content' => 'B']);

        $sessions->reset('user-a');

        $this->assertSame([], $sessions->getMessages('user-a'));
        $this->assertSame([
            ['role' => 'user', 'content' => 'B'],
        ], $sessions->getMessages('user-b'));
    }

    public function test_it_round_trips_tool_calls_and_tool_call_ids(): void
    {
        $sessions = new SessionManager;

        $sessions->append('tools-session', [
            'role' => 'assistant',
            'content' => null,
            'tool_calls' => [[
                'id' => 'call-1',
                'type' => 'function',
                'function' => ['name' => 'query_order', 'arguments' => '{"order_id":"A1001"}'],
            ]],
        ]);
        $sessions->append('tools-session', [
            'role' => 'tool',
            'tool_call_id' => 'call-1',
            'content' => '{"status":"已发货"}',
        ]);

        $messages = $sessions->getMessages('tools-session');

        $this->assertSame('call-1', $messages[0]['tool_calls'][0]['id']);
        $this->assertSame('query_order', $messages[0]['tool_calls'][0]['function']['name']);
        $this->assertNull($messages[0]['content']);
        $this->assertSame('call-1', $messages[1]['tool_call_id']);
        $this->assertSame('{"status":"已发货"}', $messages[1]['content']);
    }

    public function test_it_records_session_metadata_for_monitoring(): void
    {
        $sessions = new SessionManager;
        $sessions->append('meta-session', ['role' => 'system', 'content' => '你是客服']);

        $session = AgentSession::query()->where('session_id', 'meta-session')->first();

        $this->assertNotNull($session);
        $this->assertSame('你是客服', $session->system_prompt);
        $this->assertNotNull($session->last_active_at);
        $this->assertTrue((new SessionManager)->exists('meta-session'));
        $this->assertFalse((new SessionManager)->exists('missing-session'));
    }
}
