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
     * @param  array<string, mixed>  $result
     */
    public function record(?string $sessionId, string $toolName, string $arguments, array $result, int $durationMs): void
    {
        try {
            ToolCallLog::create([
                'session_id' => $sessionId,
                'tool_name' => $toolName,
                'args_json' => $this->decodeArguments($arguments),
                'result_json' => $result,
                'duration_ms' => $durationMs,
                'success' => ! isset($result['error']),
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
