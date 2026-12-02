<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ToolCallLog extends Model
{
    public $timestamps = false;

    protected $table = 'tool_calls_log';

    protected $fillable = [
        'session_id',
        'tool_name',
        'args_json',
        'result_json',
        'duration_ms',
        'success',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'args_json' => 'array',
            'result_json' => 'array',
            'duration_ms' => 'integer',
            'success' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
