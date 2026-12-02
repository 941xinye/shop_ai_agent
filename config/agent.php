<?php

return [
    // OpenAI 兼容接口地址；Qwen / 豆包换成各自的兼容地址即可
    'base_url' => env('LLM_BASE_URL', 'https://api.deepseek.com/v1'),
    'api_key' => env('LLM_API_KEY'),
    'model' => env('LLM_MODEL', 'deepseek-chat'),

    // 单轮对话最多循环几次，防止模型反复调工具
    'max_steps' => (int) env('LLM_MAX_STEPS', 6),
    'timeout' => (int) env('LLM_TIMEOUT', 20),

    // 达到指定轮数后，仅保留 system prompt 和最近几轮完整对话
    'compress_after_rounds' => (int) env('LLM_COMPRESS_AFTER_ROUNDS', 20),
    'keep_rounds' => (int) env('LLM_KEEP_ROUNDS', 6),
];
