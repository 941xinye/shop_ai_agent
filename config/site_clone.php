<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 生成器版本
    |--------------------------------------------------------------------------
    |
    | 写入 manifest 与报告，便于后续对比不同版本产出的主题素材。
    |
    */

    'generator_version' => '1.0.0',

    // Keyed by registered domain. Never fall back to test credentials in production.
    'production_ssh' => json_decode((string) env('SITE_CLONE_PRODUCTION_SSH', '{}'), true) ?: [],

    'browser' => [
        // auto 只渲染空壳页，always 也处理部分服务端渲染的页面，off 禁用。
        'mode' => env('SITE_CLONE_BROWSER_MODE', 'auto'),
        'path' => env('SITE_CLONE_BROWSER_PATH'),
    ],

    /*
    |--------------------------------------------------------------------------
    | 抓取限额
    |--------------------------------------------------------------------------
    |
    | 所有抓取任务共用同一套上限，避免一次仿站拖垮队列或耗尽磁盘。
    |
    */

    'crawl' => [
        'max_pages' => (int) env('SITE_CLONE_MAX_PAGES', 20),
        'max_depth' => (int) env('SITE_CLONE_MAX_DEPTH', 2),
        'max_total_bytes' => (int) env('SITE_CLONE_MAX_TOTAL_BYTES', 100 * 1024 * 1024),
        'max_html_bytes' => (int) env('SITE_CLONE_MAX_HTML_BYTES', 2 * 1024 * 1024),
        'max_asset_bytes' => (int) env('SITE_CLONE_MAX_ASSET_BYTES', 5 * 1024 * 1024),
        'concurrency' => (int) env('SITE_CLONE_CONCURRENCY', 3),
        'delay_ms' => (int) env('SITE_CLONE_DELAY_MS', 200),
        'connect_timeout' => (int) env('SITE_CLONE_CONNECT_TIMEOUT', 5),
        'request_timeout' => (int) env('SITE_CLONE_REQUEST_TIMEOUT', 15),
        'max_redirects' => (int) env('SITE_CLONE_MAX_REDIRECTS', 5),
        'user_agent' => env('SITE_CLONE_USER_AGENT', 'ShopAgentSiteClone/1.0 (+authorized clone request)'),
    ],

    /*
    |--------------------------------------------------------------------------
    | 页面采样
    |--------------------------------------------------------------------------
    |
    | 功能页只用于提取视觉样式，不复制其 HTML 与业务逻辑。
    |
    */

    'samples' => [
        'home' => 1,
        'shop' => 1,
        'product' => (int) env('SITE_CLONE_PRODUCT_LIMIT', 3),
        'category' => 2,
        'cart' => 1,
        'checkout' => 1,
        'account' => 1,
        'search' => 1,
        'content' => 6,
    ],

    /*
    |--------------------------------------------------------------------------
    | 交付与下载
    |--------------------------------------------------------------------------
    */

    'confirmation_ttl_minutes' => (int) env('SITE_CLONE_CONFIRM_TTL_MINUTES', 10),
    'artifact_ttl_hours' => (int) env('SITE_CLONE_ARTIFACT_TTL_HOURS', 24),
    'storage_path' => 'site-clone',

    /*
    |--------------------------------------------------------------------------
    | 队列
    |--------------------------------------------------------------------------
    |
    | 抓取与打包走独立连接，避免与普通客服队列互相拖慢。
    |
    */

    'queue' => [
        'connection' => 'site_clone',
        'name' => 'site-clone',
    ],

    /*
    |--------------------------------------------------------------------------
    | 主题信息
    |--------------------------------------------------------------------------
    */

    'theme' => [
        'slug' => 'shop-agent-clone',
        'name' => 'Shop Agent Clone',
        'author' => 'Shop Agent',
    ],

];
