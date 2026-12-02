<?php

namespace App\Agent\Tools;

/**
 * 上下文感知工具接口 —— 工具需要访问当前会话状态（如选中的独立站）时实现此接口。
 *
 * 与 ToolInterface::execute() 并行，ToolRegistry 会自动选择合适的方法。
 * 不需要 session_id 的工具（如 apply_coupon、get_return_policy）继续用 ToolInterface 即可。
 */
interface ContextAwareToolInterface
{
    /**
     * 带会话上下文执行。
     *
     * @param  array<string, mixed>  $args  模型传入的参数
     * @param  string|null  $sessionId  当前会话 ID，Planner 等无会话场景为 null
     */
    public function executeWithContext(array $args, ?string $sessionId): array;
}
