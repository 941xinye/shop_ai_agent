<?php

use App\Http\Controllers\Api\AgentChatController;
use Illuminate\Support\Facades\Route;

// Phase 4 REST API：同步/异步对话、历史查询、会话重置
Route::post('/agent/chat', [AgentChatController::class, 'chat']);
Route::get('/agent/session/{session}', [AgentChatController::class, 'show']);
Route::delete('/agent/session/{session}', [AgentChatController::class, 'destroy']);
