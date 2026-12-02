<?php

use App\Http\Controllers\AgentChatController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Phase 2 观察面板：Web 端流式对话 + 工具调用时间线
Route::get('/agent', [AgentChatController::class, 'index'])->name('agent.chat');
Route::get('/agent/stream', [AgentChatController::class, 'stream'])->name('agent.stream');
