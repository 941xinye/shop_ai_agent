<?php

namespace App\Agent;

use App\Agent\Integrations\CurrentStoreManager;
use Throwable;

/**
 * 带会话记忆的 ReAct Agent。
 *
 * 负责会话读写、上下文压缩、用户画像注入；循环本身交给 ReactLoop。
 * 不同专职 Agent 只需要换 system prompt 和工具集，不需要重复实现对话逻辑。
 *
 * 会话中持久化的 system 消息只作为结构占位：默认每轮请求都会替换成当前 Agent 的
 * system prompt，因此多个 Agent 共享同一个 session 时既能延续上下文，又不会串角色。
 */
class ReactAgent
{
    // =====================================================================
    // 会话状态
    // =====================================================================

    /** @var array<int, array<string, mixed>> 当前会话的对话上下文 */
    private array $messages = [];

    private string $sessionId = '';

    private ReactLoop $loop;

    public function __construct(
        private SessionManager $sessions,
        private ContextCompressor $compressor,
        private ToolRegistry $tools,
        private LLMClient $llm,
        private string $systemPrompt,
        private ?UserProfileManager $profiles = null,
        private ?CurrentStoreManager $storeManager = null,
    ) {
        $this->profiles ??= new UserProfileManager;
        $this->loop = new ReactLoop($llm);
    }

    /**
     * 多轮对话：把用户输入追加进上下文，然后跑 ReAct 循环直到模型给出最终回答。
     *
     * $onToolCall 用于观察工具执行过程（CLI 打印 / Web 面板）：
     * fn(string $name, string $argsJson, array $result)
     *
     * 默认每轮都注入当前 Agent 自己的 system prompt，避免共享会话时沿用上一个 Agent 的提示词。
     * 只有需要刻意复用会话中已持久化 prompt 的场景才传 $useStoredSystemPrompt=true。
     */
    public function chat(
        string $sessionId,
        string $input,
        ?callable $onToolCall = null,
        bool $useStoredSystemPrompt = false,
    ): string {
        return $this->converse($sessionId, $input, null, $onToolCall, $useStoredSystemPrompt);
    }

    /**
     * 流式对话：模型每吐出一个片段就回调 $onToken，CLI / SSE 可以边生成边显示。
     *
     * @param  callable(string): void  $onToken
     * @param  (callable(string, string, array): void)|null  $onToolCall
     */
    public function chatStream(
        string $sessionId,
        string $input,
        callable $onToken,
        ?callable $onToolCall = null,
        bool $useStoredSystemPrompt = false,
    ): string {
        return $this->converse($sessionId, $input, $onToken, $onToolCall, $useStoredSystemPrompt);
    }

    /**
     * 清空会话历史和用户画像。
     */
    public function reset(string $sessionId): void
    {
        $this->sessions->reset($sessionId);
        $this->profiles->reset($sessionId);
    }

    /**
     * @param  (callable(string): void)|null  $onToken
     * @param  (callable(string, string, array): void)|null  $onToolCall
     */
    private function converse(
        string $sessionId,
        string $input,
        ?callable $onToken,
        ?callable $onToolCall,
        bool $useStoredSystemPrompt,
    ): string {
        $this->sessionId = $sessionId;
        $this->messages = $this->sessions->getMessages($sessionId);

        // 新 session 自动注入默认选中站点（如果 config 里配了 STORE_DEFAULT）
        $this->storeManager?->applyDefault($sessionId);

        // 新会话写入一条 system 消息占位，让 messages 结构保持稳定（压缩逻辑也依赖它）。
        // 真正发给模型的 system prompt 在 requestMessages() 里按当前 Agent 重新注入，
        // 因此共享会话切换到其他 Agent 时不会沿用这里的旧提示词。
        if ($this->messages === []) {
            $this->appendMessage([
                'role' => 'system',
                'content' => $this->systemPrompt,
            ]);
        }

        // 1. 先把用户输入写入 messages，role=user
        $this->appendMessage(['role' => 'user', 'content' => $input]);
        $this->compressIfNeeded();

        // 2. 交给 ReAct 循环；只持久化循环新产生的消息，避免把画像注入写回会话。
        return $this->loop->run(
            $this->requestMessages($useStoredSystemPrompt),
            $this->tools,
            $onToken,
            $onToolCall,
            fn (array $message) => $this->appendMessage($message),
            $this->sessionId,
        );
    }

    /**
     * 发给模型前处理 system prompt：
     * - 会话里持久化的 system 消息仅作占位，默认不使用其内容；
     * - 默认使用当前 Agent 自己的 system prompt，再拼上用户画像；
     * - useStoredSystemPrompt=true 时才沿用会话里已经持久化的 system prompt；
     * - 只在请求副本上修改，持久化的 messages 保持原样。
     *
     * @return array<int, array<string, mixed>>
     */
    private function requestMessages(bool $useStoredSystemPrompt = false): array
    {
        $profile = $this->profiles->toPrompt($this->profiles->get($this->sessionId));
        $messages = $this->messages;

        foreach ($messages as $index => $message) {
            if (($message['role'] ?? null) === 'system') {
                $content = $useStoredSystemPrompt
                    ? (string) ($message['content'] ?? '')
                    : $this->systemPrompt;

                if ($profile !== '') {
                    $content = trim($content."\n\n".$profile);
                }

                $messages[$index]['content'] = $content;

                return $messages;
            }
        }

        $content = $useStoredSystemPrompt ? '' : $this->systemPrompt;

        if ($profile !== '') {
            $content = trim($content."\n\n".$profile);
        }

        array_unshift($messages, ['role' => 'system', 'content' => $content]);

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
}
