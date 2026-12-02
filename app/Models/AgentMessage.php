<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Agent 对话消息模型。
 *
 * 一条记录对应会话中的单条消息（用户 / 助手 / 工具），按 step_order 排序还原对话顺序；
 * tool_calls 保存模型请求的工具调用列表，tool_call_id 用于工具结果消息与调用匹配。
 */
class AgentMessage extends Model
{
    protected $fillable = [
        'session_id',    // 所属会话（关联 AgentSession.session_id）
        'role',          // 消息角色：user / assistant / tool
        'content',       // 文本内容（工具消息可为空）
        'tool_calls',    // assistant 消息请求的工具调用列表（JSON 数组）
        'tool_call_id',  // tool 角色消息对应的工具调用 ID，用于结果匹配
        'step_order',    // 同一会话内的消息序号，用于排序
    ];

    protected function casts(): array
    {
        return [
            // JSON 字段读出时自动转为数组
            'tool_calls' => 'array',
            'step_order' => 'integer',
        ];
    }
}
