<?php

namespace App\Http\Controllers;

use App\Agent\ServiceDesk;
use App\Http\ChatSessionAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Web 端 Agent 对话控制器。
 *
 * 提供聊天页面视图（index）与 SSE 流式对话接口（stream），
 * 浏览器通过 EventSource 订阅模型生成过程。
 */
class AgentChatController extends Controller
{
    /**
     * 渲染聊天页面视图。
     */
    public function index(): View
    {
        return view('agent-chat');
    }

    /**
     * SSE 流式对话：浏览器用 EventSource 订阅，模型边生成边推送。
     *
     * 事件类型：
     *   start   {session}                       一轮开始
     *   route   {agent, reason, sentiment, handoff} 路由结果与情绪判断
     *   handoff {reason, sentiment}             需要转人工
     *   token   {content}                       模型吐出的文本片段
     *   tool    {name, arguments, result}       一次工具调用
     *   done    {answer, agent, sentiment, handoff} 最终回答
     *   error   {message}                       异常信息
     */
    public function stream(Request $request, ServiceDesk $desk, ChatSessionAccess $access): StreamedResponse|JsonResponse
    {
        // EventSource 无法处理重定向，参数校验失败时直接返回 JSON 422
        $validator = Validator::make($request->query(), [
            'session' => ['required', 'string', 'max:64'],
            'message' => ['required', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $validated = $validator->validated();
        $sessionId = $access->web($request, $validated['session']);

        return response()->stream(function () use ($desk, $validated, $sessionId): void {
            $emit = function (string $event, array $data): void {
                echo "event: {$event}\n";
                echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE)."\n\n";

                if (ob_get_level() > 0) {
                    @ob_flush();
                }

                flush();
            };

            try {
                $emit('start', ['session' => $validated['session']]);

                $result = $desk->handle(
                    $sessionId,
                    $validated['message'],
                    fn (string $chunk) => $emit('token', ['content' => $chunk]),
                    fn (string $name, string $arguments, array $result) => $emit('tool', [
                        'name' => $name,
                        'arguments' => $arguments,
                        'result' => $result,
                    ]),
                    fn (array $route) => $emit('route', $route),
                    fn (array $route) => $emit('handoff', [
                        'reason' => $route['reason'],
                        'sentiment' => $route['sentiment'],
                    ]),
                );

                $emit('done', [
                    'answer' => $result['answer'],
                    'agent' => $result['agent'],
                    'sentiment' => $result['sentiment'],
                    'handoff' => $result['handoff'],
                ]);
            } catch (Throwable $e) {
                $emit('error', ['message' => $e->getMessage()]);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
