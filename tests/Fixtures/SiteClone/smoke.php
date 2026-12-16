<?php

// Each phase runs in a fresh process with the disposable test installation as cwd.
if (PHP_SAPI !== 'cli' || ! is_file('wordpress/wp-content/db.php') || ! is_file('theme.zip')) {
    exit(1);
}
$phase = $argv[1];
$_SERVER = array_merge($_SERVER, [
    'HTTP_HOST' => '127.0.0.1:19876', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REQUEST_URI' => '/',
    'SERVER_NAME' => '127.0.0.1', 'SERVER_PORT' => 19876, 'REQUEST_METHOD' => 'GET',
    'REMOTE_ADDR' => '127.0.0.1', 'PHP_SELF' => '/index.php',
]);
if ($phase === 'install') {
    define('WP_INSTALLING', true);
}
define('WP_LOAD_IMPORTERS', true);
define('WP_USE_THEMES', true);
require 'wordpress/wp-load.php';
require_once ABSPATH.'wp-admin/includes/admin.php';

function checkSmoke(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

if ($phase === 'install') {
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    wp_install('Smoke', 'tester', 'tester@example.invalid', false, '', bin2hex(random_bytes(24)));
} elseif ($phase === 'activate') {
    wp_set_current_user(1);
    foreach (['woocommerce/woocommerce.php', 'wordpress-importer/wordpress-importer.php'] as $plugin) {
        $result = activate_plugin($plugin);
        checkSmoke(! is_wp_error($result), $plugin);
    }
    switch_theme('shop-agent-clone');
    checkSmoke(get_stylesheet() === 'shop-agent-clone', 'theme');
} elseif ($phase === 'import') {
    wp_set_current_user(1);
    $importer = new WP_Import;
    $importer->fetch_attachments = false;
    $importer->import(getcwd().'/content.xml');
    checkSmoke((int) wp_count_posts('product')->publish === 8, 'expected eight products');
} else {
    $productId = get_posts(['post_type' => 'product', 'numberposts' => 1, 'fields' => 'ids'])[0];
    $_GET = match ($phase) {
        'home' => [],
        'shop' => ['post_type' => 'product'],
        'detail' => ['post_type' => 'product', 'p' => $productId],
        default => ['page_id' => wc_get_page_id($phase)],
    };
    $_REQUEST = $_GET;
    $_SERVER['QUERY_STRING'] = http_build_query($_GET);
    $_SERVER['REQUEST_URI'] = '/?'.$_SERVER['QUERY_STRING'];
    if (in_array($phase, ['cart', 'checkout'], true)) {
        wc_load_cart();
        WC()->cart->add_to_cart($productId);
        checkSmoke(WC()->cart->get_cart_contents_count() === 1, 'cart count');
    }
    ob_start();
    require 'wordpress/wp-blog-header.php';
    $html = ob_get_clean();
    $expected = match ($phase) {
        'home','shop' => 'add_to_cart_button',
        'detail' => 'single_add_to_cart_button',
        'cart' => 'wc-block-cart',
        'checkout' => 'wc-block-checkout',
        'myaccount' => 'woocommerce-form-login',
    };
    checkSmoke(str_contains($html, $expected), "Missing $expected");
}
echo "PASS $phase";
