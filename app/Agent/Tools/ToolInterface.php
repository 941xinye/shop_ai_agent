<?php

namespace App\Agent\Tools;

/**
 * Agent 工具统一接口 —— 所有可被大模型调用的工具都必须实现。
 *
 * 工具通过 name()/description()/parameters() 向模型暴露自身能力，
 * 实际调用走 execute()（无会话上下文）；需要会话状态的工具另实现
 * ContextAwareToolInterface::executeWithContext()，由 ToolRegistry 自动选择。
 */
interface ToolInterface
{
    /**
     * 返回工具的唯一名称，供模型在调用时指定。
     *
     * @return string 工具名，如 query_order
     */
    public function name(): string;

    /**
     * 返回工具的人类可读描述，供模型判断何时调用该工具。
     *
     * @return string 工具功能说明
     */
    public function description(): string;

    /**
     * 返回工具的参数定义（JSON Schema 风格的关联数组）。
     *
     * @return array<string, mixed> 含 type/properties/required 等字段的参数 schema
     */
    public function parameters(): array;

    /**
     * 无会话上下文执行工具。
     *
     * 需要会话的工具在此返回错误提示，由 Registry 改走 executeWithContext()。
     *
     * @param  array<string, mixed>  $args  模型传入的参数
     * @return array<string, mixed> 执行结果或错误信息
     */
    public function execute(array $args): array;
}
