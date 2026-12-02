<?php

namespace App\Agent;

/**
 * Planner Agent：先规划、再逐步执行、最后汇总。
 *
 * 与 ReAct 的「一步一看」不同，Planner 会先把任务拆成步骤列表，
 * 每一步内部仍用 ReactLoop 执行（因此每步都能调用工具），最后统一汇总。
 */
class PlannerAgent
{
    private const PLAN_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'steps' => [
                'type' => 'array',
                'minItems' => 3,
                'maxItems' => 6,
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string'],
                        'instruction' => ['type' => 'string'],
                    ],
                    'required' => ['title', 'instruction'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'required' => ['steps'],
        'additionalProperties' => false,
    ];

    private ReactLoop $loop;

    public function __construct(
        private LLMClient $llm,
        private ToolRegistry $tools,
    ) {
        $this->loop = new ReactLoop($llm);
    }

    /**
     * 把复杂任务拆成 3-6 个可执行步骤。
     *
     * @return array<int, array{title: string, instruction: string}>
     */
    public function plan(string $task): array
    {
        $tools = array_map(
            fn (array $definition): string => $definition['function']['name'].'：'.$definition['function']['description'],
            $this->tools->definitions(),
        );

        $result = $this->llm->chatStructured([
            [
                'role' => 'system',
                'content' => '你是任务规划器。把用户任务拆成 3-6 个可执行步骤，每步都要能用下面的工具完成。只输出计划，不要执行。可用工具：'
                    .implode("\n", $tools),
            ],
            ['role' => 'user', 'content' => $task],
        ], self::PLAN_SCHEMA);

        return $this->normalizeSteps($result['steps'] ?? [], $task);
    }

    /**
     * 执行「规划 -> 逐步 ReAct -> 汇总」的完整流程。
     *
     * @param  (callable(array<int, array{title: string, instruction: string}>): void)|null  $onPlan
     * @param  (callable(int, array{title: string, instruction: string}, string): void)|null  $onStep
     * @param  (callable(string, string, array): void)|null  $onToolCall
     * @return array{plan: array<int, array{title: string, instruction: string}>, results: array<int, string>, answer: string}
     */
    public function execute(
        string $task,
        ?callable $onPlan = null,
        ?callable $onStep = null,
        ?callable $onToolCall = null,
        ?string $sessionId = null,
    ): array {
        $plan = $this->plan($task);
        $onPlan?->__invoke($plan);

        $results = [];
        $total = count($plan);

        foreach ($plan as $index => $step) {
            $previous = $results === [] ? '无' : json_encode($results, JSON_UNESCAPED_UNICODE);

            $result = $this->loop->run(
                [
                    [
                        'role' => 'system',
                        'content' => sprintf(
                            '你是跨境电商任务执行器。当前执行计划第 %d/%d 步：%s。只完成这一步并给出简洁结论，不要跳步。前序步骤结果：%s。只依据工具返回值，不要编造。',
                            $index + 1,
                            $total,
                            $step['title'],
                            $previous,
                        ),
                    ],
                    ['role' => 'user', 'content' => $step['instruction']."\n\n原始任务：".$task],
                ],
                $this->tools,
                null,
                $onToolCall,
                null,
                $sessionId,
            );

            $results[] = $result;
            $onStep?->__invoke($index, $step, $result);
        }

        return [
            'plan' => $plan,
            'results' => $results,
            'answer' => $this->summarize($task, $results),
        ];
    }

    /**
     * 模型输出不保证严格符合 Schema，这里做一次边界收敛。
     *
     * @param  array<int, mixed>  $steps
     * @return array<int, array{title: string, instruction: string}>
     */
    private function normalizeSteps(array $steps, string $task): array
    {
        $normalized = [];

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }

            $title = trim((string) ($step['title'] ?? ''));
            $instruction = trim((string) ($step['instruction'] ?? ''));

            if ($title === '' || $instruction === '') {
                continue;
            }

            $normalized[] = ['title' => $title, 'instruction' => $instruction];
        }

        if ($normalized === []) {
            return [['title' => '直接回答', 'instruction' => $task]];
        }

        return array_slice($normalized, 0, (int) config('agent.planner_max_steps'));
    }

    /**
     * @param  array<int, string>  $results
     */
    private function summarize(string $task, array $results): string
    {
        $message = $this->llm->chat([
            [
                'role' => 'system',
                'content' => '你是汇总助手。根据各步骤执行结果，完整、简洁地回答用户任务；只使用给定结果，不要编造。',
            ],
            [
                'role' => 'user',
                'content' => "原始任务：{$task}\n\n各步骤执行结果：".json_encode($results, JSON_UNESCAPED_UNICODE),
            ],
        ]);

        $answer = trim((string) ($message['content'] ?? ''));

        return $answer === '' ? implode("\n", $results) : $answer;
    }
}
