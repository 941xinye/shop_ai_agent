<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Agent 会话模型。
 *
 * 一条会话对应一次多轮对话上下文：session_id 是业务主键（与前端/飞书通道共用），
 * user_id 归属用户，system_prompt 保存该会话的系统提示词，last_active_at 记录最近活跃时间。
 */
class AgentSession extends Model
{
    protected $fillable = [
        'session_id',      // 业务会话 ID（非自增主键），消息/工具日志均以此关联
        'user_id',         // 归属用户
        'system_prompt',   // 该会话使用的系统提示词快照
        'last_active_at',  // 最近一次活跃时间，用于会话保活/排序
    ];

    protected function casts(): array
    {
        return [
            // last_active_at 读出时转为 Carbon 实例
            'last_active_at' => 'datetime',
        ];
    }

    /**
     * 会话下的全部消息。
     *
     * 注意关联键：外键与本地键都使用业务字段 session_id，而非 Eloquent 默认的 agent_session_id。
     *
     * @return HasMany<int, AgentMessage>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(AgentMessage::class, 'session_id', 'session_id');
    }
}
