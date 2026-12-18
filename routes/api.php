<?php

use App\Http\Controllers\Api\AgentChatController;
use App\Http\Controllers\WebhookController;
use App\Http\Middleware\AuthenticateAgentApi;
use Illuminate\Support\Facades\Route;

// Phase 4 REST API：同步/异步对话、历史查询、会话重置
Route::prefix('agent')->middleware(AuthenticateAgentApi::class)->group(function () {
    Route::post('chat', [AgentChatController::class, 'chat']);
    Route::get('session/{session}', [AgentChatController::class, 'show']);
    Route::delete('session/{session}', [AgentChatController::class, 'destroy']);
});

// Phase 5.4 Webhook：Shopify / WooCommerce 事件反向推送
// 不经过 throttle 中间件，保证 3 秒内响应
Route::withoutMiddleware('throttle:api')->group(function () {
    Route::post('/webhook/{provider}/{storeName}', WebhookController::class);
});
