<?php

// CLI-only integration bridge. Never load a WordPress installation other than the disposable fixture.
if (PHP_SAPI !== 'cli' || ! is_file('wordpress/wp-content/db.php')
    || ! is_file('review-copy.sqlite') || ! is_file('theme.zip')
    || hash_file('sha256', 'wordpress/wp-config.php') !== hash_file('sha256', __DIR__.'/../SiteClone/wp-config.php')) {
    exit(1);
}
$batch = ($argv[1] ?? '') === 'batch';
$notifications = ($argv[1] ?? '') === 'notifications';
$db = realpath('review-copy.sqlite');
if ($batch || $notifications) {
    if (! preg_match('/^[a-f0-9]{32}$/D', $argv[2] ?? '')) {
        exit(1);
    }
    $dir = sys_get_temp_dir().'/team-smoke-'.$argv[2];
    $copy = $dir.'/woo.sqlite';
    if (! is_file($dir.'/test.sqlite') || file_exists($copy) || ! copy($db, $copy)) {
        exit(1);
    }
    $db = realpath($copy);
}
define('DB_PATH', $db);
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
if (($argv[1] ?? '') === 'article') {
    $post = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    if (($post['status'] ?? null) !== 'draft' || array_diff(array_keys($post), ['title', 'content', 'status', 'slug'])) {
        exit(4);
    }
    $request = new WP_REST_Request('POST', '/wp/v2/posts');
    $request->set_body_params($post);
    $response = rest_do_request($request);
    $id = $response->get_data()['id'] ?? 0;
    if ($response->get_status() !== 201 || ! $id || get_post_status($id) !== 'draft' || ! str_contains(get_post_field('post_content', $id), '50g')) {
        exit(5);
    }
    echo json_encode(['id' => $id, 'status' => 'draft'], JSON_THROW_ON_ERROR);
    exit;
}
$createWatch = static function (string $sku, ?string $weight): int {
    $product = new WC_Product_Simple;
    $product->set_sku($sku);
    $product->set_name($sku === 'BATCH-B' ? 'Sunrise Watch' : 'Moonlit Watch');
    $product->set_regular_price('20');
    $product->set_status('publish');
    if ($sku === 'TEST') {
        $product->set_description('<p>Original</p>');
        $product->set_short_description('Original summary');
    }
    $attributes = [];
    foreach ($weight ? ['Weight' => $weight, 'Case' => 'Steel', 'Band' => 'Cotton', 'Color' => 'Green'] : [] as $name => $value) {
        $attribute = new WC_Product_Attribute;
        $attribute->set_name($name);
        $attribute->set_options([$value]);
        $attribute->set_visible(true);
        $attributes[] = $attribute;
    }
    $product->set_attributes($attributes);

    return $product->save();
};
if ($notifications) {
    require __DIR__.'/woo-notifications.php';
    exit;
}
if ($batch) {
    $catalog = [];
    foreach (['BATCH-A' => '50g', 'BATCH-B' => '70g', 'NO-SPECS' => null, 'MISSING' => null] as $sku => $weight) {
        if (wc_get_product_id_by_sku($sku)) {
            throw new RuntimeException('Fixture SKU already in use');
        }
        if ($sku !== 'MISSING') {
            $createWatch($sku, $weight);
        }
        $request = new WP_REST_Request('GET', '/wc/v3/products');
        $request->set_param('sku', $sku);
        $request->set_param('status', 'publish');
        $response = rest_do_request($request);
        if ($response->get_status() !== 200 || count($response->get_data()) !== ($sku === 'MISSING' ? 0 : 1)) {
            throw new RuntimeException('Unexpected local product query result for '.$sku);
        }
        $catalog[$sku] = $response->get_data();
    }
    echo json_encode($catalog, JSON_THROW_ON_ERROR);
    exit;
}
$id = wc_get_product_id_by_sku('TEST') ?: $createWatch('TEST', '50g');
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
