<?php

namespace Tests\Unit\Agent;

use App\Agent\SessionManager;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SessionManagerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_it_isolates_messages_by_session_id(): void
    {
        if (! class_exists(SessionManager::class)) {
            $this->fail('SessionManager 尚未实现。');
        }

        $sessions = new SessionManager;
        $message = ['role' => 'user', 'content' => '我的订单是 A1001'];

        $this->assertSame([], $sessions->getMessages('user-a'));

        $sessions->append('user-a', $message);

        $this->assertSame([$message], $sessions->getMessages('user-a'));
        $this->assertSame([], $sessions->getMessages('user-b'));
    }

    public function test_reset_clears_only_the_requested_session(): void
    {
        if (! class_exists(SessionManager::class)) {
            $this->fail('SessionManager 尚未实现。');
        }

        $sessions = new SessionManager;
        $sessions->append('user-a', ['role' => 'user', 'content' => 'A']);
        $sessions->append('user-b', ['role' => 'user', 'content' => 'B']);

        $sessions->reset('user-a');

        $this->assertSame([], $sessions->getMessages('user-a'));
        $this->assertSame([
            ['role' => 'user', 'content' => 'B'],
        ], $sessions->getMessages('user-b'));
    }
}
