<?php

namespace App\Agent;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * ReAct 循环内核：请求模型 → 执行 tool_calls → 回写结果 → 再请求，直到模型给出最终回答。
 *
 * 这里不关心会话、压缩和用户画像，只处理「messages + tools -> 回答」。
 * 这样客服 Agent、Planner 的每个步骤、专职 Agent 都能复用同一套循环。
 */
class ReactLoop
{
    private ToolCallLogger $toolLogs;

    public function __construct(
        private LLMClient $llm,
        ?ToolCallLogger $toolLogs = null,
    ) {
        $this->toolLogs = $toolLogs ?? new ToolCallLogger;
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages  已包含 system / user 的初始上下文
     * @param  (callable(string): void)|null  $onToken  模型每吐出一个文本片段时回调
     * @param  (callable(string, string, array): void)|null  $onToolCall  每次工具执行后回调
     * @param  (callable(array<string, mixed>): void)|null  $onMessage  每产生一条新消息时回调（用于持久化）
     * @param  string|null  $sessionId  用于工具调用日志归属；Planner 等无会话场景可为空
     * @return string 模型的最终回答
     */
    public function run(
        array $messages,
        ToolRegistry $tools,
        ?callable $onToken = null,
        ?callable $onToolCall = null,
        ?callable $onMessage = null,
        ?string $sessionId = null,
    ): string {
        // max_steps 是保险丝：防止模型陷入「调工具 -> 再调 -> ...」的死循环
        $maxSteps = (int) config('agent.max_steps');

        for ($step = 0; $step < $maxSteps; $step++) {
            $message = $this->llm->chat($messages, $tools->definitions(), $onToken);

            // 没有 tool_calls，说明模型已经给出最终回答，循环结束
            if (empty($message['tool_calls'])) {
                $content = trim((string) ($message['content'] ?? ''));

                if ($content === '') {
                    throw new RuntimeException('模型返回空回答，对话上下文：'.json_encode($messages, JSON_UNESCAPED_UNICODE));
                }

                $onMessage?->__invoke(['role' => 'assistant', 'content' => $content]);

                return $content;
            }

            // 必须保留 tool_calls 字段，因为后面的 role=tool 消息要用 tool_call_id 与之对应
            $assistant = [
                'role' => 'assistant',
                'content' => $message['content'] ?? null,
                'tool_calls' => $message['tool_calls'],
            ];
            $messages[] = $assistant;
            $onMessage?->__invoke($assistant);

            // 模型一次可能要求调用多个工具，逐个执行
            foreach ($message['tool_calls'] as $call) {
                $name = $call['function']['name'] ?? '';
                // arguments 是 JSON 字符串（不是数组），例如 "{\"order_id\":\"A1001\"}"
                $arguments = $call['function']['arguments'] ?? '{}';

                $startedAt = microtime(true);
                $result = $this->runTool($tools, $name, $arguments, $sessionId);
                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

                // 落库用于分析慢工具和调用成功率，失败不影响主流程
                $this->toolLogs->record($sessionId, $name, $arguments, $result, $durationMs);

                $onToolCall?->__invoke($name, $arguments, $result);

                $toolMessage = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'] ?? '',
                    'content' => json_encode($result, JSON_UNESCAPED_UNICODE),
                ];
                $messages[] = $toolMessage;
                $onMessage?->__invoke($toolMessage);
            }
        }

        // 超过 max_steps 仍未收敛，直接中止，避免无限循环拖垮服务
        // 命中率是重要信号：过高说明规划或工具设计有问题，而不是模型能力不足
        Log::channel('agent')->warning('max_steps_reached', [
            'session_id' => $sessionId,
            'max_steps' => $maxSteps,
            'message_count' => count($messages),
        ]);

        $answer = '超过最大步数，已中止。';
        $onMessage?->__invoke(['role' => 'assistant', 'content' => $answer]);

        return $answer;
    }

    /**
     * 执行工具；任何异常都转成 error 交还模型，而不是让程序崩掉。
     *
     * 工具报错后追加一条反思提示，让模型显式选择：换参数重试、换工具、还是如实告知用户。
     *
     * @return array<string, mixed>
     */
    private function runTool(ToolRegistry $tools, string $name, string $arguments, ?string $sessionId = null): array
    {
        try {
            // arguments 是模型生成的 JSON 字符串，可能为空，也可能格式错误，
            // 所以统一兜底成 '{}'，并用 JSON_THROW_ON_ERROR 显式暴露解析失败。
            $args = json_decode($arguments ?: '{}', true, 512, JSON_THROW_ON_ERROR);

            $result = $tools->execute($name, $args, $sessionId);
        } catch (Throwable $e) {
            $result = ['error' => '工具执行失败：'.$e->getMessage()];
        }

        return $this->reflectOnError($result);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function reflectOnError(array $result): array
    {
        if (! config('agent.reflection_enabled') || ! isset($result['error'])) {
            return $result;
        }

        $result['reflection'] = '工具返回了错误信息。请先分析原因，再选择：换参数重试、换另一个工具、或如实告知用户暂时查不到。不要重复完全相同的调用。';

        return $result;
    }
}
