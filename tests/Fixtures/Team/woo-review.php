<?php

// CLI-only integration bridge. Never load a WordPress installation other than the disposable fixture.
if (PHP_SAPI !== 'cli' || ! is_file('wordpress/wp-content/db.php')
    || ! is_file('review-copy.sqlite') || ! is_file('theme.zip')
    || hash_file('sha256', 'wordpress/wp-config.php') !== hash_file('sha256', __DIR__.'/../SiteClone/wp-config.php')) {
    exit(1);
}
define('DB_PATH', realpath('review-copy.sqlite'));
$_SERVER = array_merge($_SERVER, [
    'HTTP_HOST' => '127.0.0.1:19876', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REQUEST_URI' => '/',
    'SERVER_NAME' => '127.0.0.1', 'SERVER_PORT' => 19876, 'REQUEST_METHOD' => 'GET',
    'REMOTE_ADDR' => '127.0.0.1', 'PHP_SELF' => '/index.php',
]);
require 'wordpress/wp-load.php';
if (! defined('FQDB') || realpath(FQDB) !== DB_PATH || ! WP_HTTP_BLOCK_EXTERNAL) {
    exit(2);
}
wp_set_current_user(1);
$id = wc_get_product_id_by_sku('TEST');
if (! $id) {
    $product = new WC_Product_Simple;
    $product->set_sku('TEST');
    $product->set_name('Moonlit Watch');
    $product->set_regular_price('20');
    $product->set_status('publish');
    $product->set_description('<p>Original</p>');
    $product->set_short_description('Original summary');
    $attributes = [];
    foreach (['Weight' => '50g', 'Case' => 'Steel', 'Band' => 'Cotton', 'Color' => 'Green'] as $name => $value) {
        $attribute = new WC_Product_Attribute;
        $attribute->set_name($name);
        $attribute->set_options([$value]);
        $attribute->set_visible(true);
        $attributes[] = $attribute;
    }
    $product->set_attributes($attributes);
    $id = $product->save();
}
$fields = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (array_diff(array_keys($fields), ['name', 'short_description', 'description'])) {
    exit(3);
}
$request = new WP_REST_Request($fields ? 'PUT' : 'GET', '/wc/v3/products/'.$id);
$request->set_param('context', 'edit');
foreach ($fields as $key => $value) {
    $request->set_param($key, $value);
}
$response = rest_do_request($request);
if ($response->get_status() !== 200) {
    throw new RuntimeException('Local WooCommerce REST status '.$response->get_status());
}
echo json_encode($response->get_data(), JSON_THROW_ON_ERROR);
