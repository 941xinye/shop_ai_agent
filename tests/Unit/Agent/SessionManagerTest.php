<?php

namespace Tests\Unit\Agent;

use App\Agent\SessionManager;
use Illuminate\Contracts\Cache\LockTimeoutException;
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

    public function test_append_fails_fast_when_another_writer_holds_the_session_lock(): void
    {
        config()->set('agent.session_lock_wait', 0);

        $lock = Cache::lock('agent:session-lock:user-a', 5);
        $this->assertTrue($lock->get());

        try {
            $this->expectException(LockTimeoutException::class);
            (new SessionManager)->append('user-a', ['role' => 'user', 'content' => '并发写入']);
        } finally {
            $lock->release();
        }
    }

    public function test_append_succeeds_after_the_session_lock_is_released(): void
    {
        $lock = Cache::lock('agent:session-lock:user-a', 5);
        $this->assertTrue($lock->get());
        $lock->release();

        (new SessionManager)->append('user-a', ['role' => 'user', 'content' => '恢复写入']);

        $this->assertSame([
            ['role' => 'user', 'content' => '恢复写入'],
        ], (new SessionManager)->getMessages('user-a'));
    }
}
