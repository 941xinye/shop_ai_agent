<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 一键仿站任务：独立状态机，产物为私有、限时下载的 WooCommerce 主题素材包。
 */
class SiteCloneRun extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'parameters' => 'array',
            'result' => 'array',
            'confirmation_expires_at' => 'datetime',
            'artifact_expires_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
