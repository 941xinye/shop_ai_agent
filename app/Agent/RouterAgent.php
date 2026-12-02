<?php

namespace App\Agent;

/**
 * Router Agent：先判断意图，再把请求交给专职 Agent。
 *
 * 路由本身是一次独立的 LLM 调用（结构化输出），并会参考当前会话的近期对话。
 * 所有专职 Agent 共享同一份会话与用户画像，只是每轮请求会切换成自己角色的 system prompt。
 */
class RouterAgent
{
    /**
     * @param  array<string, array{name: string, description: string, agent: ReactAgent}>  $specialists
     */
    public function __construct(
        private LLMClient $llm,
        private SessionManager $sessions,
        private array $specialists,
        private string $fallback = 'customer_service',
    ) {}

    /**
     * 只做意图判断，不执行任务。
     *
     * 传入 $sessionId 时会带上近期对话，帮助模型理解「那退货呢」这类追问。
     *
     * @return array{agent: string, reason: string}
     */
    public function route(string $input, ?string $sessionId = null): array
    {
        $catalog = [];

        foreach ($this->specialists as $key => $specialist) {
            $catalog[] = "- {$key}（{$specialist['name']}）：{$specialist['description']}";
        }

        $system = "你是意图路由 Agent。根据用户问题选择最合适的专职 Agent，只输出路由结果，不要回答用户问题。候选：\n"
            .implode("\n", $catalog)
            ."\n无法判断时选择 {$this->fallback}。";

        $history = $sessionId === null ? '' : $this->recentHistory($sessionId);

        if ($history !== '') {
            $system .= "\n\n最近对话（用于理解追问和指代，不要直接复述）：\n".$history;
        }

        $result = $this->llm->chatStructured([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $input],
        ], $this->routeSchema());

        return [
            'agent' => $this->resolveAgent((string) ($result['agent'] ?? '')),
            'reason' => trim((string) ($result['reason'] ?? '')) ?: '按默认策略路由',
        ];
    }

    /**
     * 把请求交给路由结果对应的专职 Agent（共享会话，切换角色的 system prompt）。
     *
     * @param  array{agent: string, reason: string}  $route
     * @param  (callable(string): void)|null  $onToken
     * @param  (callable(string, string, array): void)|null  $onToolCall
     */
    public function dispatch(
        string $sessionId,
        array $route,
        string $input,
        ?callable $onToken = null,
        ?callable $onToolCall = null,
    ): string {
        $agent = $this->resolveAgent($route['agent']);
        $specialist = $this->specialists[$agent]['agent'];

        return $onToken === null
            ? $specialist->chat($sessionId, $input, $onToolCall)
            : $specialist->chatStream($sessionId, $input, $onToken, $onToolCall);
    }

    /**
     * 路由 + 执行的便捷入口。
     *
     * @param  (callable(string): void)|null  $onToken
     * @param  (callable(string, string, array): void)|null  $onToolCall
     * @return array{agent: string, reason: string, answer: string}
     */
    public function handle(
        string $sessionId,
        string $input,
        ?callable $onToken = null,
        ?callable $onToolCall = null,
    ): array {
        $route = $this->route($input, $sessionId);

        return [
            ...$route,
            'answer' => $this->dispatch($sessionId, $route, $input, $onToken, $onToolCall),
        ];
    }

    /**
     * 共享会话只需要清理一次。
     */
    public function reset(string $sessionId): void
    {
        $key = array_key_first($this->specialists);

        if ($key === null) {
            return;
        }

        $this->specialists[$key]['agent']->reset($sessionId);
    }

    /**
     * 提取最近几轮用户/助手文本，供路由判断指代和追问。
     */
    private function recentHistory(string $sessionId, int $limit = 6): string
    {
        $lines = [];

        foreach ($this->sessions->getMessages($sessionId) as $message) {
            $role = $message['role'] ?? '';

            if ($role !== 'user' && $role !== 'assistant') {
                continue;
            }

            $content = trim((string) ($message['content'] ?? ''));

            if ($content === '') {
                continue;
            }

            $lines[] = ($role === 'user' ? '用户' : '助手').'：'.mb_substr($content, 0, 200);
        }

        return implode("\n", array_slice($lines, -$limit));
    }

    private function resolveAgent(string $agent): string
    {
        if (isset($this->specialists[$agent])) {
            return $agent;
        }

        if (isset($this->specialists[$this->fallback])) {
            return $this->fallback;
        }

        return (string) array_key_first($this->specialists);
    }

    /**
     * @return array<string, mixed>
     */
    private function routeSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'agent' => ['type' => 'string', 'enum' => array_keys($this->specialists)],
                'reason' => ['type' => 'string'],
            ],
            'required' => ['agent', 'reason'],
            'additionalProperties' => false,
        ];
    }
}
