<?php

use App\Http\Controllers\AgentChatController;
use App\Http\Controllers\EnvironmentCredentialController;
use App\Http\Controllers\SiteCloneDownloadController;
use App\Http\Controllers\Webhook\FeishuWebhookController;
use App\Http\Middleware\RequireHttps;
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

// 环境搭建凭证只通过短期签名的一次性表单提交，不经飞书消息或卡片回调。
Route::get('/environment-setup/credentials/{run:uuid}', [EnvironmentCredentialController::class, 'show'])
    ->middleware([RequireHttps::class, 'signed', 'throttle:10,1'])->name('environment-setup.credentials.show');
Route::post('/environment-setup/credentials/{run:uuid}', [EnvironmentCredentialController::class, 'store'])
    ->middleware([RequireHttps::class, 'signed', 'throttle:5,1'])->name('environment-setup.credentials.store');

// 仿站产物只允许通过短期签名、HTTPS 链接从私有目录下载。
Route::get('/site-clone/download/{run:uuid}', SiteCloneDownloadController::class)
    ->middleware([RequireHttps::class, 'signed', 'throttle:10,1'])->name('site-clone.download');
