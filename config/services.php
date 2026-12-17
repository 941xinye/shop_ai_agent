<?php

// 测试环境搭建自动生成的站点配置；正式环境站点请手动写入下方 sites 静态列表。
$generatedStoreSites = is_file(__DIR__.'/../storage/app/environment-setup/store-sites.php')
    ? require __DIR__.'/../storage/app/environment-setup/store-sites.php'
    : [];

$localSite = env('APP_ENV') === 'local' ? env('TEAM_P01_DIR') : null;
if ($localSite) {
    $generatedStoreSites[] = [
        'name' => 'p01', 'label' => '本机验收站', 'driver' => 'woocommerce',
        'environment' => 'test', 'currency' => 'USD',
        'url' => 'https://127.0.0.1:19943', 'ca_file' => $localSite.'/cert.pem',
        'webhook_secret' => env('TEAM_P01_WEBHOOK_SECRET'),
        'notification_chat_id' => env('TEAM_P01_NOTIFICATION_CHAT_ID'),
        'notification_until' => env('TEAM_P01_NOTIFICATION_UNTIL'),
        'consumer_key' => env('TEAM_P01_KEY'), 'consumer_secret' => env('TEAM_P01_SECRET'),
        'listing_approvers' => array_values(array_filter([env('TEAM_P01_APPROVER')])),
        'target_market' => 'UK', 'usage_scope_by_sku' => ['TEST' => ['daily wear']],
    ];
}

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
    /*
    |--------------------------------------------------------------------------
    | 飞书应用（Phase 6）
    |--------------------------------------------------------------------------
    |
    | 企业自建应用的鉴权与事件订阅配置：
    |   - app_id / app_secret        : 换取 tenant_access_token
    |   - verification_token         : 事件回调的校验 token（防伪造）
    |   - encrypt_key                : 事件加密密钥，留空表示不加密
    |   - base_url                   : 开放平台地址，一般无需修改
    |
    */
    'feishu' => [
        'ops_chat_id' => env('FEISHU_OPS_CHAT_ID'),
        'ops_drill' => (bool) env('FEISHU_OPS_DRILL', false),
        'app_id' => env('FEISHU_APP_ID'),
        'app_secret' => env('FEISHU_APP_SECRET'),
        'event_mode' => env('FEISHU_EVENT_MODE', 'webhook'),
        'ws_node_binary' => env('FEISHU_WS_NODE_BINARY', 'node'),
        'ws_ready_timeout_ms' => (int) env('FEISHU_WS_READY_TIMEOUT_MS', 15000),
        'verification_token' => env('FEISHU_VERIFICATION_TOKEN'),
        'encrypt_key' => env('FEISHU_ENCRYPT_KEY'),
        'base_url' => env('FEISHU_BASE_URL', 'https://open.feishu.cn'),
        'timeout' => (int) env('FEISHU_TIMEOUT', 10),
    ],

    'store' => [
        'p01_dir' => $localSite,
        'default' => env('STORE_DEFAULT', null), // 默认选中站点名；null = 首次使用需手动选
        'cache_enabled' => (bool) env('STORE_CACHE_ENABLED', true),
        'low_stock_threshold' => (int) env('STORE_LOW_STOCK_THRESHOLD', 5),
        'report_timezone' => env('STORE_REPORT_TIMEZONE', 'Asia/Shanghai'),
        'alert_claim_minutes' => (int) env('STORE_ALERT_CLAIM_MINUTES', 60),
        'alert_work_minutes' => (int) env('STORE_ALERT_WORK_MINUTES', 1440),
        'alert_supervisors' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_ALERT_SUPERVISORS', ''))))),
        'alert_operators' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_ALERT_OPERATORS', ''))))),
        'alerts' => [
            'sales_drop_percent' => (int) env('STORE_ALERT_SALES_DROP_PERCENT', 50),
            'refund_percent' => (int) env('STORE_ALERT_REFUND_PERCENT', 20),
            'zero_days' => (int) env('STORE_ALERT_ZERO_DAYS', 3),
        ],

        // 出网代理：直连独立站被重置时启用（如 QuickQ 的本地 HTTP 代理）
        'proxy' => env('STORE_HTTP_PROXY') ?: null,

        'sites' => array_merge([
            // Mock 站点 —— 开发测试用
            [
                'name' => 'default',
                'label' => '本地测试站',
                'driver' => 'mock',
                'currency' => 'USD',
            ],
            // Shopify 示例 —— 美国站
            // 鉴权二选一：
            //   a) 2026 起的 Client Credentials 模式（推荐，token 自动刷新）：
            //      填 client_id + client_secret，access_token 留空；
            //   b) Legacy 永久 Token（2026 年前创建的 custom app）：填 access_token。
            [
                'name' => 'us',
                'label' => '美国站',
                'driver' => 'shopify',
                'currency' => 'USD',
                'domain' => env('SHOPIFY_US_DOMAIN'),
                'access_token' => env('SHOPIFY_US_ACCESS_TOKEN'),
                'client_id' => env('SHOPIFY_US_CLIENT_ID'),
                'client_secret' => env('SHOPIFY_US_CLIENT_SECRET'),
                'api_version' => env('SHOPIFY_API_VERSION', '2024-01'),
                'timeout' => (int) env('SHOPIFY_TIMEOUT', 15),
                'webhook_secret' => env('SHOPIFY_US_WEBHOOK_SECRET'),
                'notification_chat_id' => env('SHOPIFY_US_NOTIFICATION_CHAT_ID'),
            ],

            // Shopify 示例 —— 欧洲站
            [
                'name' => 'eu',
                'label' => '欧洲站',
                'driver' => 'shopify',
                'currency' => 'EUR',
                'domain' => env('SHOPIFY_EU_DOMAIN'),
                'access_token' => env('SHOPIFY_EU_ACCESS_TOKEN'),
                'client_id' => env('SHOPIFY_EU_CLIENT_ID'),
                'client_secret' => env('SHOPIFY_EU_CLIENT_SECRET'),
                'api_version' => env('SHOPIFY_API_VERSION', '2024-01'),
                'timeout' => (int) env('SHOPIFY_TIMEOUT', 15),
                'webhook_secret' => env('SHOPIFY_EU_WEBHOOK_SECRET'),
                'notification_chat_id' => env('SHOPIFY_EU_NOTIFICATION_CHAT_ID'),
            ],

            // WooCommerce 示例 —— 日本站
            [
                'name' => 'chermory',
                'label' => '宠物站',
                'driver' => 'woocommerce',
                'currency' => 'USD',
                'url' => env('WOOCOMMERCE_JP_URL'),
                'consumer_key' => env('WOOCOMMERCE_JP_KEY'),
                'consumer_secret' => env('WOOCOMMERCE_JP_SECRET'),
                'timeout' => (int) env('WOOCOMMERCE_TIMEOUT', 15),
                'webhook_secret' => env('WOOCOMMERCE_JP_WEBHOOK_SECRET'),
                'notification_chat_id' => env('WOOCOMMERCE_JP_NOTIFICATION_CHAT_ID'),
            ],
        ], $generatedStoreSites),
    ],

];
