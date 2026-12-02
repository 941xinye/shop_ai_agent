<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgentSession extends Model
{
    protected $fillable = [
        'session_id',
        'user_id',
        'system_prompt',
        'last_active_at',
    ];

    protected function casts(): array
    {
        return [
            'last_active_at' => 'datetime',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AgentMessage::class, 'session_id', 'session_id');
    }
}
