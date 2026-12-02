<?php

namespace App\Agent;

use App\Models\ToolCallLog;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 工具调用观测：把每次工具调用的参数、结果和耗时写入 tool_calls_log。
 *
 * 记录失败不能影响主流程，因此所有异常都只写日志。
 */
class ToolCallLogger
{
    /**
     * 记录一次工具调用。
     *
     * 写库失败不抛出——观测不能影响主流程，仅写 agent 日志告警。
     *
     * @param  string|null  $sessionId  触发调用的会话 ID（飞书命令路径可能为空）
     * @param  string  $toolName  工具名
     * @param  string  $arguments  工具入参（JSON 字符串）
     * @param  array<string, mixed>  $result  工具返回结果
     * @param  int  $durationMs  调用耗时（毫秒）
     */
    public function record(?string $sessionId, string $toolName, string $arguments, array $result, int $durationMs): void
    {
        try {
            ToolCallLog::create([
                'session_id' => $sessionId,
                'tool_name' => $toolName,
                // arguments 是模型给出的 JSON 字符串，解码后入库；解码失败存 null
                'args_json' => $this->decodeArguments($arguments),
                'result_json' => $result,
                'duration_ms' => $durationMs,
                // 约定：结果中带 error 键视为失败，否则成功
                'success' => ! isset($result['error']),
                // 模型关闭了自动时间戳，这里手动写入创建时间
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::channel('agent')->warning('tool_call_log_failed', [
                'tool' => $toolName,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeArguments(string $arguments): ?array
    {
        $decoded = json_decode($arguments ?: '{}', true);

        return is_array($decoded) ? $decoded : null;
    }
}
