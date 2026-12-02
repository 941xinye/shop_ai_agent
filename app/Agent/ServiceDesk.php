<?php

namespace App\Agent;

use Illuminate\Support\Facades\Log;

/**
 * 客服业务编排入口（Phase 7）。
 *
 * 把「路由 -> 情绪安抚 -> 转人工」串成一条业务链路：
 *   1. RouterAgent 一次结构化调用判断专职 Agent、用户情绪、是否需要转人工；
 *   2. 命中转人工时记录日志（供后续接入工单系统），并通知调用方；
 *   3. 情绪为 negative / angry 时在回答前补一句安抚语，避免冷冰冰地直接回答。
 *
 * Web、飞书、API、CLI 共用这一层，保证不同渠道的业务策略一致。
 */
class ServiceDesk
{
    public function __construct(private RouterAgent $router) {}

    /**
     * @param  (callable(string): void)|null  $onToken
     * @param  (callable(string, string, array): void)|null  $onToolCall
     * @param  (callable(array{agent: string, reason: string, sentiment: string, handoff: bool}): void)|null  $onRoute
     * @param  (callable(array{agent: string, reason: string, sentiment: string, handoff: bool}): void)|null  $onHandoff
     * @return array{agent: string, reason: string, sentiment: string, handoff: bool, answer: string}
     */
    public function handle(
        string $sessionId,
        string $input,
        ?callable $onToken = null,
        ?callable $onToolCall = null,
        ?callable $onRoute = null,
        ?callable $onHandoff = null,
    ): array {
        $route = $this->router->route($input, $sessionId);

        // 模型判定需要人工但路由没落到转人工时，以 handoff 字段为准强制纠正
        if ($route['handoff'] && $route['agent'] !== 'human_handoff') {
            $route['agent'] = 'human_handoff';
        }

        $onRoute?->__invoke($route);

        if ($route['agent'] === 'human_handoff') {
            $this->recordHandoff($sessionId, $input, $route);
            $onHandoff?->__invoke($route);
        }

        $soothe = $this->soothingPrefix($route['sentiment']);

        // 流式模式下先吐出安抚语，再进入专职 Agent 的循环
        if ($soothe !== '' && $onToken !== null) {
            $onToken($soothe);
        }

        $answer = $this->router->dispatch($sessionId, $route, $input, $onToken, $onToolCall);

        return [
            'agent' => $route['agent'],
            'reason' => $route['reason'],
            'sentiment' => $route['sentiment'],
            'handoff' => $route['agent'] === 'human_handoff',
            'answer' => $soothe.$answer,
        ];
    }

    public function reset(string $sessionId): void
    {
        $this->router->reset($sessionId);
    }

    /**
     * @param  array{agent: string, reason: string, sentiment: string, handoff: bool}  $route
     */
    private function recordHandoff(string $sessionId, string $input, array $route): void
    {
        Log::channel('agent')->warning('agent_handoff', [
            'session_id' => $sessionId,
            'sentiment' => $route['sentiment'],
            'reason' => $route['reason'],
            'input' => mb_substr($input, 0, 200),
        ]);
    }

    /**
     * 只在用户明显不满时安抚；positive / neutral 不打扰正常回答。
     */
    private function soothingPrefix(string $sentiment): string
    {
        return match ($sentiment) {
            'angry' => '很抱歉给您带来这么差的体验，我理解您的心情。',
            'negative' => '很抱歉让您有这样的感受，我马上帮您处理。',
            default => '',
        };
    }
}
