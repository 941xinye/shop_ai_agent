<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AgentMessage extends Model
{
    protected $fillable = [
        'session_id',
        'role',
        'content',
        'tool_calls',
        'tool_call_id',
        'step_order',
    ];

    protected function casts(): array
    {
        return [
            'tool_calls' => 'array',
            'step_order' => 'integer',
        ];
    }
}
