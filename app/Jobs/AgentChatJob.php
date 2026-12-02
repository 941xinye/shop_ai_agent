<?php

namespace App\Jobs;

use App\Agent\ServiceDesk;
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

    // 单轮对话（含慢工具）最长执行 180 秒，超时由队列强制终止
    public int $timeout = 180;

    /**
     * @param  string  $sessionId  目标会话 ID（AgentSession.session_id）
     * @param  string  $input  用户本轮输入文本
     */
    public function __construct(
        public string $sessionId,
        public string $input,
    ) {}

    /**
     * 执行一轮 ReAct 对话：委托 ServiceDesk 处理，结果由其写入 agent_messages。
     *
     * @param  ServiceDesk  $desk  对话编排服务
     */
    public function handle(ServiceDesk $desk): void
    {
        $desk->handle($this->sessionId, $this->input);
    }

    /**
     * 任务最终失败回调：仅记录 agent 日志，不重试（$tries = 1）。
     *
     * @param  Throwable  $e  导致失败的异常
     */
    public function failed(Throwable $e): void
    {
        Log::channel('agent')->error('agent_chat_job_failed', [
            'session_id' => $this->sessionId,
            'error' => $e->getMessage(),
        ]);
    }
}
