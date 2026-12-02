<?php

namespace App\Agent;

/**
 * 客服 Agent（Phase 0 的最小 Agent）。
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
 * 这个循环就是 ReAct（Reason + Act）的简化版。
 * 具体循环、会话、压缩、画像逻辑已经抽到 ReactAgent，客服 Agent 只保留自己的 system prompt。
 */
class CustomerServiceAgent extends ReactAgent
{
    private const SYSTEM_PROMPT = '你是跨境电商客服助手。只依据工具返回值回答，查不到就直说，不要编造。'
        ."\n\n".'展示工具返回的商品、订单等列表或表格时，编号必须使用该条数据真实的 id 字段值，禁止使用 1、2、3 之类的顺序序号。';

    /**
     * 注入会话管理、上下文压缩、工具注册、LLM 客户端与用户画像管理器，
     * 并以客服场景的系统提示词初始化父类 ReAct 循环。
     *
     * @param  SessionManager  $sessions  会话存储与读取
     * @param  ContextCompressor  $compressor  历史上下文压缩器
     * @param  ToolRegistry  $tools  可用工具注册表
     * @param  LLMClient  $llm  模型调用客户端
     * @param  UserProfileManager|null  $profiles  用户画像管理器（可空）
     */
    public function __construct(
        SessionManager $sessions,
        ContextCompressor $compressor,
        ToolRegistry $tools,
        LLMClient $llm,
        ?UserProfileManager $profiles = null,
    ) {
        parent::__construct($sessions, $compressor, $tools, $llm, self::SYSTEM_PROMPT, $profiles);
    }
}
