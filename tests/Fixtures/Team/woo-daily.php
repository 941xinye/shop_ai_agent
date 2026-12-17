<?php

// Only bootstrap a temporary copy of the verified P01 fixture.
$nonce = getenv('DAILY_RUN');
if (! in_array(PHP_SAPI, ['cli', 'cli-server'], true) || ! preg_match('/^[a-f0-9]{32}$/D', (string) $nonce)
    || ! is_file('wordpress/wp-content/db.php') || ! is_file('db.sqlite')
    || hash_file('sha256', 'wordpress/wp-config.php') !== hash_file('sha256', __DIR__.'/../SiteClone/wp-config.php')) {
    exit(1);
}
$root = sys_get_temp_dir().'/daily-'.$nonce;
$copy = $root.'/woo.sqlite';
$host = '127.0.0.1:'.(int) getenv('DAILY_PORT');
define('WP_HOME', 'https://'.$host);
define('WP_SITEURL', WP_HOME);
define('DB_PATH', $copy);
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = $host;
$_SERVER['SERVER_PORT'] = (int) getenv('DAILY_PORT');
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path !== '/wp-json/wc/v3/orders' || $_SERVER['REQUEST_METHOD'] !== 'GET'
        || isset($_GET['_method']) || isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']) || ! is_file($copy)) {
        http_response_code(404);
        exit;
    }
    $_GET['rest_route'] = '/wc/v3/orders';
    require 'wordpress/index.php';
    exit;
}
if (! is_file($root.'/test.sqlite') || file_exists($copy) || ! copy('db.sqlite', $copy)) {
    exit(1);
}
$_SERVER += ['REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'SERVER_NAME' => '127.0.0.1'];
require 'wordpress/wp-load.php';
if (! defined('FQDB') || realpath(FQDB) !== realpath($copy) || ! WP_HTTP_BLOCK_EXTERNAL) {
    exit(2);
}
wp_set_current_user(1);
$notifications = true;
$daily = true;
require __DIR__.'/woo-notifications.php';
