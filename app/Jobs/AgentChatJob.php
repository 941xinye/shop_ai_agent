<?php

namespace App\Jobs;

use App\Agent\CustomerServiceAgent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 队列异步执行一轮完整 ReAct 对话。
 *
 * HTTP 入口只负责创建 session 并投递任务，Web 请求不会被慢工具或长回答阻塞；
 * 结果由 Agent 写入 agent_messages，前端轮询 GET /api/agent/session/{id} 获取。
 */
class AgentChatJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // 队列重试会让模型重新生成回答并重复写消息，这里不做自动重试
    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        public string $sessionId,
        public string $input,
    ) {}

    public function handle(CustomerServiceAgent $agent): void
    {
        $agent->chat($this->sessionId, $this->input);
    }

    public function failed(Throwable $e): void
    {
        Log::channel('agent')->error('agent_chat_job_failed', [
            'session_id' => $this->sessionId,
            'error' => $e->getMessage(),
        ]);
    }
}
