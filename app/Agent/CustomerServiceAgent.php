<?php

namespace App\Agent;

use RuntimeException;
use Throwable;

/**
 * 最小 Agent（Phase 0 注释版）：没有 Agent 框架，只有工具调用循环。
 *
 * 一次完整对话的流程：
 *
 *   用户输入
 *     -> 带上 tools 请求模型 /chat/completions
 *     -> 模型返回 tool_calls（要调用哪些工具、传什么参数）
 *     -> 本地执行工具，把结果以 role=tool 写回 messages
 *     -> 再请求模型
 *     -> 直到模型不再返回 tool_calls，给出最终回答
 *
 * 这个循环就是 ReAct（Reason + Act）的简化版，也是所有 Agent 框架的基石。
 *
 * messages 里只有四种 role：
 *   system    系统提示词，设定人设和边界（每次请求都带上，永远在第一条）
 *   user      用户说的话
 *   assistant 模型的输出；如果它决定调工具，这条消息会带 tool_calls 而没有（或只有部分）content
 *   tool      工具执行结果，必须用 tool_call_id 指明"这是哪一个 tool_call 的结果"
 */
class CustomerServiceAgent
{
    private const SYSTEM_PROMPT = '你是跨境电商客服助手。只依据工具返回值回答，查不到就直说，不要编造。';

    // =====================================================================
    // 会话状态
    // =====================================================================

    /** @var array<int, array<string, mixed>> 当前会话的对话上下文 */
    private array $messages = [];

    private string $sessionId;

    public function __construct(
        private SessionManager $sessions,
        private ContextCompressor $compressor,
        private ToolRegistry $tools,
        private LLMClient $llm,
        private ?UserProfileManager $profiles = null,
    ) {
        $this->profiles ??= new UserProfileManager;
    }

    /**
     * 多轮对话：把用户输入追加进上下文，然后跑 ReAct 循环直到模型给出最终回答。
     *
     * $onToolCall 用于观察工具执行过程（CLI 打印 / Web 面板）：
     * fn(string $name, string $argsJson, array $result)
     */
    public function chat(string $sessionId, string $input, ?callable $onToolCall = null): string
    {
        return $this->converse($sessionId, $input, null, $onToolCall);
    }

    /**
     * 流式对话：模型每吐出一个片段就回调 $onToken，CLI / SSE 可以边生成边显示。
     *
     * @param  callable(string): void  $onToken
     * @param  (callable(string, string, array): void)|null  $onToolCall
     */
    public function chatStream(string $sessionId, string $input, callable $onToken, ?callable $onToolCall = null): string
    {
        return $this->converse($sessionId, $input, $onToken, $onToolCall);
    }

    /**
     * @param  (callable(string): void)|null  $onToken
     * @param  (callable(string, string, array): void)|null  $onToolCall
     */
    private function converse(string $sessionId, string $input, ?callable $onToken, ?callable $onToolCall): string
    {
        $this->sessionId = $sessionId;
        $this->messages = $this->sessions->getMessages($sessionId);

        // 新会话先写入 system prompt，后续请求都从 Cache 恢复完整上下文。
        if ($this->messages === []) {
            $this->appendMessage([
                'role' => 'system',
                'content' => self::SYSTEM_PROMPT,
            ]);
        }

        // 1. 先把用户输入写入 messages，role=user
        $this->appendMessage(['role' => 'user', 'content' => $input]);
        $this->compressIfNeeded();

        // max_steps 是保险丝：防止模型陷入"调工具 -> 再调 -> ..."的死循环
        $maxSteps = config('agent.max_steps');

        for ($step = 0; $step < $maxSteps; $step++) {
            // 2. 请求模型。注意每次请求都带完整 messages，模型才能看到历史工具结果。
            //    请求时动态注入用户画像，但画像不写回会话，避免污染持久化上下文。
            $message = $this->llm->chat($this->requestMessages(), $this->tools->definitions(), $onToken);

            // 3. 没有 tool_calls，说明模型已经给出最终回答，循环结束
            if (empty($message['tool_calls'])) {
                $content = trim((string) ($message['content'] ?? ''));

                if ($content === '') {
                    throw new RuntimeException('模型返回空回答，对话上下文：'.json_encode($this->messages, JSON_UNESCAPED_UNICODE));
                }

                $this->appendMessage(['role' => 'assistant', 'content' => $content]);

                return $content;
            }

            // 4. 有 tool_calls：先把这条 assistant 消息原样写入上下文。
            //    必须保留 tool_calls 字段，因为后面的 role=tool 消息要用 tool_call_id 与之对应。
            $this->appendAssistant($message);

            // 5. 模型一次可能要求调用多个工具，逐个执行
            foreach ($message['tool_calls'] as $call) {
                $name = $call['function']['name'] ?? '';
                // arguments 是 JSON 字符串（不是数组），例如 "{\"order_id\":\"A1001\"}"
                $arguments = $call['function']['arguments'] ?? '{}';
                $result = $this->runTool($name, $arguments);

                $onToolCall?->__invoke($name, $arguments, $result);

                // 6. 工具结果回写：role=tool，tool_call_id 必须和上面那条 tool_call 的 id 一致，
                //    模型靠它把"结果"和"自己刚才的调用请求"配对。
                $this->appendMessage([
                    'role' => 'tool',
                    'tool_call_id' => $call['id'] ?? '',
                    'content' => json_encode($result, JSON_UNESCAPED_UNICODE),
                ]);
            }

            // 7. 进入下一轮循环：再请求模型，让它基于工具结果继续推理/回答
        }

        // 超过 max_steps 仍未收敛，直接中止，避免无限循环拖垮服务
        $answer = '超过最大步数，已中止。';
        $this->appendMessage(['role' => 'assistant', 'content' => $answer]);

        return $answer;
    }

    /**
     * 只回传模型需要的字段，避免 reasoning_content 等额外字段污染上下文。
     *
     * tool_calls 的结构是数组，每个元素形如：
     * [
     *   'id' => 'call_xxx',
     *   'type' => 'function',
     *   'function' => ['name' => 'query_order', 'arguments' => '{"order_id":"A1001"}'],
     * ]
     */
    private function appendAssistant(array $message): void
    {
        $clean = [
            'role' => 'assistant',
            'content' => $message['content'] ?? null,
            'tool_calls' => $message['tool_calls'],
        ];

        $this->appendMessage($clean);
    }

    /**
     * 发给模型前把用户画像拼到 system prompt 上。
     *
     * 只在请求副本上修改，持久化的 messages 保持原样，画像更新后下一轮自然生效。
     *
     * @return array<int, array<string, mixed>>
     */
    private function requestMessages(): array
    {
        $profile = $this->profiles->toPrompt($this->profiles->get($this->sessionId));

        if ($profile === '') {
            return $this->messages;
        }

        $messages = $this->messages;

        foreach ($messages as $index => $message) {
            if (($message['role'] ?? null) === 'system') {
                $messages[$index]['content'] = trim(((string) ($message['content'] ?? ''))."\n\n".$profile);

                return $messages;
            }
        }

        array_unshift($messages, ['role' => 'system', 'content' => $profile]);

        return $messages;
    }

    private function compressIfNeeded(): void
    {
        $rounds = count(array_filter(
            $this->messages,
            fn (array $message): bool => ($message['role'] ?? null) === 'user',
        ));

        if ($rounds < config('agent.compress_after_rounds')) {
            return;
        }

        // 压缩前先提炼稳定画像，避免「我是 VIP」这类早期信息被截断丢掉。
        $this->extractProfile();

        $compressed = config('agent.compression_strategy') === 'summarize'
            ? $this->compressor->summarize(
                $this->messages,
                $this->llm,
                config('agent.keep_rounds'),
            )
            : $this->compressor->truncate(
                $this->messages,
                config('agent.keep_rounds'),
            );

        // 没有更早的历史可压缩时保持原样，避免无意义的会话重写。
        if ($compressed === $this->messages) {
            return;
        }

        $this->sessions->reset($this->sessionId);
        $this->messages = [];

        foreach ($compressed as $message) {
            $this->appendMessage($message);
        }
    }

    /**
     * 用结构化输出从对话历史里提炼用户画像。
     *
     * 画像属于增强能力，提取失败（模型不支持 JSON / 网络抖动）时忽略即可，不能影响主对话。
     */
    private function extractProfile(): void
    {
        try {
            $profile = $this->llm->chatStructured(
                [[
                    'role' => 'user',
                    'content' => '请从以下客服对话历史中提取稳定的用户画像。只提取用户明确说过的信息，不要推测；没有的信息留空。对话历史：'
                        .json_encode($this->messages, JSON_UNESCAPED_UNICODE),
                ]],
                [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => ['string', 'null']],
                        'vip_level' => ['type' => ['string', 'null']],
                        'preferences' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'facts' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['name', 'vip_level', 'preferences', 'facts'],
                    'additionalProperties' => false,
                ],
            );
        } catch (Throwable) {
            return;
        }

        $this->profiles->merge($this->sessionId, $profile);
    }

    private function appendMessage(array $message): void
    {
        $this->messages[] = $message;
        $this->sessions->append($this->sessionId, $message);
    }

    /**
     * 执行工具；任何异常都转成 error 交还模型，而不是让程序崩掉。
     *
     * 这样模型还有机会根据 error 换个参数重试，或者如实告诉用户查不到。
     */
    private function runTool(string $name, string $arguments): array
    {
        try {
            // arguments 是模型生成的 JSON 字符串，可能为空，也可能格式错误，
            // 所以统一兜底成 '{}'，并用 JSON_THROW_ON_ERROR 显式暴露解析失败。
            $args = json_decode($arguments ?: '{}', true, 512, JSON_THROW_ON_ERROR);

            return $this->tools->execute($name, $args);
        } catch (Throwable $e) {
            return ['error' => '工具执行失败：'.$e->getMessage()];
        }
    }
}
