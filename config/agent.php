<?php

return [
    // OpenAI 兼容接口地址；Qwen / 豆包换成各自的兼容地址即可
    'base_url' => env('LLM_BASE_URL', 'https://api.deepseek.com/v1'),
    'api_key' => env('LLM_API_KEY'),
    'model' => env('LLM_MODEL', 'deepseek-chat'),

    // 单轮对话最多循环几次，防止模型反复调工具
    'max_steps' => (int) env('LLM_MAX_STEPS', 6),
    'timeout' => (int) env('LLM_TIMEOUT', 20),

    // 达到指定轮数后压缩上下文：truncate 只保留最近几轮，summarize 先用模型总结旧对话
    'compress_after_rounds' => (int) env('LLM_COMPRESS_AFTER_ROUNDS', 20),
    'keep_rounds' => (int) env('LLM_KEEP_ROUNDS', 6),
    'compression_strategy' => env('LLM_COMPRESSION_STRATEGY', 'truncate'),

    // 同一会话并发写入时，等待缓存锁的秒数；超时会抛 LockTimeoutException
    'session_lock_wait' => (int) env('LLM_SESSION_LOCK_WAIT', 3),

    // 用户画像缓存时长（分钟）。画像比会话活得久一点，避免会话过期后身份信息立刻丢失
    'profile_ttl_minutes' => (int) env('LLM_PROFILE_TTL_MINUTES', 1440),

    // Phase 3：工具报错后是否追加反思提示，让模型显式选择重试/换工具/如实告知
    'reflection_enabled' => (bool) env('LLM_REFLECTION_ENABLED', true),

    // Phase 3：Planner 最多执行几个步骤（防止计划过长）
    'planner_max_steps' => (int) env('LLM_PLANNER_MAX_STEPS', 6),

    // Phase 3：知识库检索默认返回段落数
    'knowledge_limit' => (int) env('LLM_KNOWLEDGE_LIMIT', 3),
];
