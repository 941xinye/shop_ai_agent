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
    public const SENTIMENTS = ['positive', 'neutral', 'negative', 'angry'];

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
     * 一次结构化调用同时产出三件事：交给哪个专职 Agent、用户当前情绪、是否需要转人工。
     * 合并进同一次调用是为了避免每轮对话多付一次模型请求的延迟和成本。
     *
     * 传入 $sessionId 时会带上近期对话，帮助模型理解「那退货呢」这类追问。
     *
     * @return array{agent: string, reason: string, sentiment: string, handoff: bool}
     */
    public function route(string $input, ?string $sessionId = null): array
    {
        $catalog = [];

        foreach ($this->specialists as $key => $specialist) {
            $catalog[] = "- {$key}（{$specialist['name']}）：{$specialist['description']}";
        }

        $system = "你是意图路由 Agent。根据用户问题选择最合适的专职 Agent，并判断用户情绪与是否需要转人工。只输出结构化结果，不要回答用户问题。候选：\n"
            .implode("\n", $catalog)
            ."\n无法判断时选择 {$this->fallback}。"
            ."\n\n判断规则："
            ."\n- sentiment：positive 表示满意/感谢；neutral 表示普通咨询；negative 表示不满/失望；angry 表示愤怒、辱骂或强烈投诉。"
            ."\n- handoff：用户明确要求人工、属于投诉纠纷、情绪激烈，或问题超出候选 Agent 能力时为 true，否则为 false。"
            ."\n- 需要转人工时优先选择 human_handoff。";

        $history = $sessionId === null ? '' : $this->recentHistory($sessionId);

        if ($history !== '') {
            $system .= "\n\n最近对话（用于理解追问和指代，不要直接复述）：\n".$history;
        }

        $result = $this->llm->chatStructured([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $input],
        ], $this->routeSchema());

        $agent = $this->resolveAgent(trim((string) ($result['agent'] ?? '')));

        return [
            'agent' => $agent,
            'reason' => trim((string) ($result['reason'] ?? '')) ?: '按默认策略路由',
            'sentiment' => $this->normalizeSentiment($result['sentiment'] ?? null),
            // 路由本身落到 human_handoff 时也视为需要转人工，避免模型两个字段给出矛盾结果
            'handoff' => filter_var($result['handoff'] ?? false, FILTER_VALIDATE_BOOLEAN) || $agent === 'human_handoff',
        ];
    }

    /**
     * 把请求交给路由结果对应的专职 Agent（共享会话，切换角色的 system prompt）。
     *
     * @param  array{agent: string, reason: string, sentiment?: string, handoff?: bool}  $route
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
     * @return array{agent: string, reason: string, sentiment: string, handoff: bool, answer: string}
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
     * 模型输出不保证严格符合 Schema，收敛到约定的四个情绪值。
     */
    private function normalizeSentiment(mixed $sentiment): string
    {
        $sentiment = is_string($sentiment) ? strtolower(trim($sentiment)) : '';

        return in_array($sentiment, self::SENTIMENTS, true) ? $sentiment : 'neutral';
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
                'sentiment' => ['type' => 'string', 'enum' => self::SENTIMENTS],
                'handoff' => ['type' => 'boolean'],
            ],
            'required' => ['agent', 'reason', 'sentiment', 'handoff'],
            'additionalProperties' => false,
        ];
    }
}
