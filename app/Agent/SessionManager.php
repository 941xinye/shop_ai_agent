<?php

namespace App\Agent;

use App\Models\AgentMessage;
use App\Models\AgentSession;
use Illuminate\Support\Facades\DB;

/**
 * 会话存储（Phase 4 起改为数据库持久化）。
 *
 * 写入语义仍然是「追加一条消息」，因此不需要像缓存版那样做读-改-写；
 * 但在事务里锁住会话行，保证同一会话并发写入时 step_order 不会交叉。
 * App 重启、队列 worker 与 Web 请求之间都能共享同一份对话历史。
 */
class SessionManager
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function getMessages(string $sessionId): array
    {
        return AgentMessage::query()
            ->where('session_id', $sessionId)
            ->orderBy('step_order')
            ->orderBy('id')
            ->get()
            ->map(fn (AgentMessage $message): array => $this->toArray($message))
            ->all();
    }

    public function append(string $sessionId, array $message): void
    {
        DB::transaction(function () use ($sessionId, $message): void {
            // insertOrIgnore 先保证会话存在，再用加锁读拿到最新行；
            // 避免 firstOrCreate 在并发首写时读到旧快照导致重复建会话。
            AgentSession::query()->insertOrIgnore([
                'session_id' => $sessionId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $session = AgentSession::query()
                ->where('session_id', $sessionId)
                ->lockForUpdate()
                ->firstOrFail();

            $role = (string) ($message['role'] ?? '');
            $content = $this->normalizeContent($message['content'] ?? null);

            // max() 是普通快照读，MySQL 可重复读下可能看不到并发事务刚提交的消息；
            // 这里用加锁读读取最后一条，保证 step_order 严格递增。
            $lastStep = AgentMessage::query()
                ->where('session_id', $sessionId)
                ->orderByDesc('step_order')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->value('step_order');

            AgentMessage::create([
                'session_id' => $sessionId,
                'role' => $role,
                'content' => $content,
                'tool_calls' => $message['tool_calls'] ?? null,
                'tool_call_id' => $message['tool_call_id'] ?? null,
                'step_order' => ((int) $lastStep) + 1,
            ]);

            $session->forceFill([
                'last_active_at' => now(),
                'system_prompt' => $role === 'system' ? (string) $content : $session->system_prompt,
            ])->save();
        });
    }

    public function reset(string $sessionId): void
    {
        AgentMessage::query()->where('session_id', $sessionId)->delete();
    }

    public function exists(string $sessionId): bool
    {
        return AgentSession::query()->where('session_id', $sessionId)->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(AgentMessage $message): array
    {
        $item = [
            'role' => $message->role,
            'content' => $message->content,
        ];

        if ($message->tool_calls !== null) {
            $item['tool_calls'] = $message->tool_calls;
        }

        if ($message->tool_call_id !== null) {
            $item['tool_call_id'] = $message->tool_call_id;
        }

        return $item;
    }

    private function normalizeContent(mixed $content): ?string
    {
        if ($content === null || is_string($content)) {
            return $content;
        }

        return json_encode($content, JSON_UNESCAPED_UNICODE);
    }
}
