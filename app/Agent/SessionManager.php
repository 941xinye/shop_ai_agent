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
        $messages = $this->getMessages($sessionId);
        $messages[] = $message;

        Cache::put($this->key($sessionId), $messages, now()->addHour());
    }

    public function reset(string $sessionId): void
    {
        Cache::forget($this->key($sessionId));
    }

    private function key(string $sessionId): string
    {
        return "agent:session:{$sessionId}";
    }
}
