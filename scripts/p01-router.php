<?php

// Run as the PHP development server router with the isolated fixture as its working directory.
if (PHP_SAPI !== 'cli-server' || ! is_file('db.sqlite') || ! is_file('wordpress/wp-content/db.php')) {
    http_response_code(503);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$readOrders = $_SERVER['REQUEST_METHOD'] === 'GET' && ! isset($_GET['_method']) && ! isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])
    && $path === '/wp-json/wc/v3/orders';
if (! $readOrders && ! preg_match('~^/wp-json/(wc/v3/products(?:/[0-9]+)?|wp/v2/(posts(?:/[0-9]+)?|users/me))$~D', $path)) {
    http_response_code(404);
    exit;
}

define('DB_PATH', getcwd().'/db.sqlite');
define('WP_HOME', 'https://127.0.0.1:19943');
define('WP_SITEURL', WP_HOME);
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_HOST'] = '127.0.0.1:19943';
$_SERVER['SERVER_PORT'] = 19943;
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_GET['rest_route'] = substr($path, 8);
require 'wordpress/index.php';
