<?php

use App\Http\Controllers\AgentChatController;
use App\Http\Controllers\Webhook\FeishuWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Phase 2 观察面板：Web 端流式对话 + 工具调用时间线
Route::get('/agent', [AgentChatController::class, 'index'])->name('agent.chat');
Route::get('/agent/stream', [AgentChatController::class, 'stream'])->name('agent.stream');

// Phase 6 飞书事件回调（3 秒内必须返回，具体处理走队列）
Route::post('/webhook/feishu', FeishuWebhookController::class)->name('feishu.webhook');
Route::post('/webhook/feishu/card', [FeishuWebhookController::class, 'card'])->name('feishu.card');
