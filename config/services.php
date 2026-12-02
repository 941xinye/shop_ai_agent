<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 独立站数据接入（Phase 5 + 多站点）
    |--------------------------------------------------------------------------
    |
    | sites 下可以配置任意多个独立站，每个站点指定：
    |   - name      : 站点唯一标识（用户说"美国站"时 Agent 匹配这个）
    |   - label     : 展示名
    |   - driver    : mock / shopify / woocommerce
    |   - 平台专属配置
    |
    | Agent 工具通过 SwitchStoreTool 自然语言切换站点后，所有后续
    | 数据查询自动走目标站点的 Provider。
    |
    */
    'store' => [
        'default' => env('STORE_DEFAULT', null), // 默认选中站点名；null = 首次使用需手动选
        'cache_enabled' => (bool) env('STORE_CACHE_ENABLED', true),

        'sites' => [
            // Mock 站点 —— 开发测试用
            [
                'name' => 'default',
                'label' => '本地测试站',
                'driver' => 'mock',
                'currency' => 'USD',
            ],

            // Shopify 示例 —— 美国站
            [
                'name' => 'us',
                'label' => '美国站',
                'driver' => 'shopify',
                'currency' => 'USD',
                'domain' => env('SHOPIFY_US_DOMAIN'),
                'access_token' => env('SHOPIFY_US_ACCESS_TOKEN'),
                'api_version' => env('SHOPIFY_API_VERSION', '2024-01'),
                'timeout' => (int) env('SHOPIFY_TIMEOUT', 15),
            ],

            // Shopify 示例 —— 欧洲站
            [
                'name' => 'eu',
                'label' => '欧洲站',
                'driver' => 'shopify',
                'currency' => 'EUR',
                'domain' => env('SHOPIFY_EU_DOMAIN'),
                'access_token' => env('SHOPIFY_EU_ACCESS_TOKEN'),
                'api_version' => env('SHOPIFY_API_VERSION', '2024-01'),
                'timeout' => (int) env('SHOPIFY_TIMEOUT', 15),
            ],

            // WooCommerce 示例 —— 日本站
            [
                'name' => 'jp',
                'label' => '日本站',
                'driver' => 'woocommerce',
                'currency' => 'JPY',
                'url' => env('WOOCOMMERCE_JP_URL'),
                'consumer_key' => env('WOOCOMMERCE_JP_KEY'),
                'consumer_secret' => env('WOOCOMMERCE_JP_SECRET'),
                'timeout' => (int) env('WOOCOMMERCE_TIMEOUT', 15),
            ],
        ],
    ],

];
