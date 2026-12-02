<?php

namespace App\Agent;

use Illuminate\Support\Facades\Cache;

class SessionManager
{
    public function getMessages(string $sessionId): array
    {
        return Cache::get($this->key($sessionId), []);
    }

    public function append(string $sessionId, array $message): void
    {
        // 读-改-写必须串行化，否则同一会话的并发请求会互相覆盖、丢消息。
        Cache::lock($this->lockKey($sessionId), 5)
            ->block((int) config('agent.session_lock_wait'), function () use ($sessionId, $message): void {
                $messages = $this->getMessages($sessionId);
                $messages[] = $message;

                Cache::put($this->key($sessionId), $messages, now()->addHour());
            });
    }

    public function reset(string $sessionId): void
    {
        Cache::forget($this->key($sessionId));
    }

    private function key(string $sessionId): string
    {
        return "agent:session:{$sessionId}";
    }

    private function lockKey(string $sessionId): string
    {
        return "agent:session-lock:{$sessionId}";
    }
}
