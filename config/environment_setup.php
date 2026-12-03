<?php

return [
    'test' => [
        'host' => env('ENV_TEST_SSH_HOST', '192.168.161.242'),
        'port' => (int) env('ENV_TEST_SSH_PORT', 22),
        'username' => env('ENV_TEST_SSH_USER', 'deploy'),
        'private_key_path' => env('ENV_TEST_SSH_PRIVATE_KEY_PATH', 'E:\Virtual Machines\ShopAgent-BtTest\secrets\id_ed25519'),
        'known_hosts_path' => env('ENV_TEST_SSH_KNOWN_HOSTS_PATH', 'C:/Users/LENOVO/.ssh/shopagent_bt_known_hosts'),
        'domain' => env('ENV_TEST_DOMAIN', 'woo-bt.test'),
        'public_url' => env('ENV_TEST_PUBLIC_URL', 'http://woo-bt.test/'),
        'panel_url' => env('ENV_TEST_PANEL_URL', 'https://woo-bt.test:33375/d32f3f03'),
        // 一键建站成功后在测试环境写入的站点配置（合并进 services.store.sites）
        'store_sites_path' => env('ENV_TEST_STORE_SITES_PATH', ''),
        // 新建站点使用的模板站点目录；留空时按 /www/wwwroot/{domain} 推导
        // 默认模板站优先级：「设置模板站」登记的标记 > 本配置；都不可用时首次建站从头安装并登记为模板站
        'site_template_path' => env('ENV_TEST_SITE_TEMPLATE_PATH', ''),
        // 模板站点域名，用于复制对应的宝塔 Nginx 配置；留空时使用 domain
        'site_template_domain' => env('ENV_TEST_SITE_TEMPLATE_DOMAIN', ''),
        'site' => [
            'driver' => env('ENV_TEST_SITE_DRIVER', 'woocommerce'),
            'currency' => env('ENV_TEST_SITE_CURRENCY', 'USD'),
        ],
        'vm' => [
            'name' => env('ENV_TEST_VM_NAME', 'ShopAgent-NewTest'),
            'base_vhdx' => env('ENV_TEST_BASE_VHDX', ''),
            'seed_iso' => env('ENV_TEST_SEED_ISO', ''),
            'switch' => env('ENV_TEST_VM_SWITCH', 'Default Switch'),
            'memory' => (int) env('ENV_TEST_VM_MEMORY', 4294967296),
            'vcpu' => (int) env('ENV_TEST_VM_VCPU', 2),
            'host_public_key' => env('ENV_TEST_VM_HOST_PUBLIC_KEY', ''),
            'readiness_timeout' => (int) env('ENV_TEST_VM_READINESS_TIMEOUT', 1800),
            'readiness_interval' => (int) env('ENV_TEST_VM_READINESS_INTERVAL', 15),
        ],
    ],
];
