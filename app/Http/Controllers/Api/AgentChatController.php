<?php

namespace App\Http\Controllers\Api;

use App\Agent\CustomerServiceAgent;
use App\Agent\SessionManager;
use App\Http\Controllers\Controller;
use App\Jobs\AgentChatJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class AgentChatController extends Controller
{
    /**
     * 发送消息。
     *
     * 默认同步执行并直接返回回答；传 async=true 时投递队列任务，
     * 立即返回 session_id，前端轮询 GET /api/agent/session/{id} 获取结果。
     */
    public function chat(Request $request, CustomerServiceAgent $agent): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'session_id' => ['nullable', 'string', 'max:64'],
            'async' => ['sometimes', 'boolean'],
        ]);

        $sessionId = $data['session_id'] ?? (string) Str::uuid();

        if ($request->boolean('async')) {
            AgentChatJob::dispatch($sessionId, $data['message']);

            return response()->json([
                'session_id' => $sessionId,
                'status' => 'queued',
            ], 202);
        }

        $answer = $agent->chat($sessionId, $data['message']);

        return response()->json([
            'session_id' => $sessionId,
            'status' => 'completed',
            'answer' => $answer,
        ]);
    }

    /**
     * 获取历史消息（异步模式下也用它轮询结果）。
     */
    public function show(string $session, SessionManager $sessions): JsonResponse
    {
        $messages = $sessions->getMessages($session);

        if ($messages === [] && ! $sessions->exists($session)) {
            return response()->json(['message' => '会话不存在。'], 404);
        }

        return response()->json([
            'session_id' => $session,
            'messages' => $messages,
        ]);
    }

    /**
     * 清空会话历史与用户画像。
     */
    public function destroy(string $session, CustomerServiceAgent $agent): Response
    {
        $agent->reset($session);

        return response()->noContent();
    }
}
