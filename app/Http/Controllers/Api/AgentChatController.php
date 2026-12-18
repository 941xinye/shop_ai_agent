<?php

namespace App\Http\Controllers\Api;

use App\Agent\ServiceDesk;
use App\Agent\SessionManager;
use App\Http\ChatSessionAccess;
use App\Http\Controllers\Controller;
use App\Jobs\AgentChatJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Agent 对话 REST API 控制器。
 *
 * 提供发送消息（支持同步/异步队列）、查询会话历史、清空会话三个接口，
 * 供前端或第三方集成调用。
 */
class AgentChatController extends Controller
{
    public function __construct(private ChatSessionAccess $access) {}

    /**
     * 发送消息。
     *
     * 默认同步执行并直接返回回答（200）；传 async=true 时投递队列任务，
     * 立即返回 session_id（202），前端轮询 GET /api/agent/session/{id} 获取结果。
     *
     * @param  Request  $request  包含 message / session_id / async
     * @param  ServiceDesk  $desk  同步执行时的路由服务台
     * @return JsonResponse 同步完成 200；异步已入队 202；参数校验失败抛出 422
     */
    public function chat(Request $request, ServiceDesk $desk): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'session_id' => ['nullable', 'string', 'max:64', 'not_in:.,..', 'not_regex:~[/\\\\\x00-\x1F\x7F]~'],
            'async' => ['sometimes', 'boolean'],
        ]);

        $alias = $data['session_id'] ?? (string) Str::uuid();
        $sessionId = $this->access->api($request, $alias, true);

        if ($request->boolean('async')) {
            // 异步模式：投递队列任务后立即返回，由 worker 异步执行并写入会话
            AgentChatJob::dispatch($sessionId, $data['message']);

            return response()->json([
                'session_id' => $alias,
                'status' => 'queued',
            ], 202);
        }

        $result = $desk->handle($sessionId, $data['message']);

        return response()->json([
            'session_id' => $alias,
            'status' => 'completed',
            'agent' => $result['agent'],
            'sentiment' => $result['sentiment'],
            'handoff' => $result['handoff'],
            'answer' => $result['answer'],
        ]);
    }

    /**
     * 获取历史消息（异步模式下也用它轮询结果）。
     */
    public function show(string $session, Request $request, SessionManager $sessions): JsonResponse
    {
        $messages = $sessions->getMessages($this->access->api($request, $session));

        return response()->json([
            'session_id' => $session,
            'messages' => $messages,
        ]);
    }

    /**
     * 清空会话历史与用户画像。
     */
    public function destroy(string $session, Request $request, ServiceDesk $desk): Response
    {
        $desk->reset($this->access->api($request, $session));

        return response()->noContent();
    }
}
