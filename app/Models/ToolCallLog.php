<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 工具调用日志模型。
 *
 * 对应表 tool_calls_log，记录每次工具调用的入参、出参、耗时与成败，用于观测与排障。
 * 不使用 Eloquent 自动时间戳（$timestamps = false），created_at 由写入方手动赋值。
 */
class ToolCallLog extends Model
{
    // 关闭自动维护 updated_at；created_at 手动写入，见 ToolCallLogger::record()
    public $timestamps = false;

    protected $table = 'tool_calls_log';

    protected $fillable = [
        'session_id',   // 触发本次调用的会话（可能为空，如飞书命令快速路径）
        'tool_name',    // 被调用的工具名
        'args_json',    // 工具入参（JSON 解码后的数组）
        'result_json',  // 工具返回结果（数组）
        'duration_ms',  // 调用耗时（毫秒）
        'success',      // 是否成功：结果中不含 error 键即为成功
        'created_at',   // 调用发生时间（手动写入）
    ];

    protected function casts(): array
    {
        return [
            // JSON 列读出时转为数组
            'args_json' => 'array',
            'result_json' => 'array',
            'duration_ms' => 'integer',
            'success' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
