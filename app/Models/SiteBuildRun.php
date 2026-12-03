<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 一键建站任务：与环境搭建完全独立，只有在环境校验通过后才进入建站步骤。
 */
class SiteBuildRun extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'result' => 'array',
            'finished_at' => 'datetime',
        ];
    }
}
