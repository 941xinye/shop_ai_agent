<?php

// Loaded by woo-review.php only after verifying the disposable SQLite copy.
if (PHP_SAPI !== 'cli' || empty($notifications) || ! defined('FQDB') || realpath(FQDB) !== realpath($copy)) {
    exit(1);
}
add_filter('pre_wp_mail', '__return_true');
$events = [];
$url = 'https://receiver.invalid/notifications';
add_filter('pre_http_request', static function ($pre, $args, $target) use (&$events, $url) {
    if ($target !== $url) {
        return new WP_Error('offline');
    }
    $events[] = ['headers' => $args['headers'], 'body' => $args['body']];

    return ['response' => ['code' => 200, 'message' => 'OK'], 'headers' => [], 'body' => '{}', 'cookies' => []];
}, 10, 3);
$secret = trim(stream_get_contents(STDIN));
if (! preg_match('/^[a-f0-9]{64}$/D', $secret)) {
    exit(1);
}
$emit = static function (string $topic, int $id) use ($secret, $url) {
    $hook = new WC_Webhook;
    $hook->set_user_id(1);
    $hook->set_api_version('wp_api_v3');
    $hook->set_topic($topic);
    $hook->set_secret($secret);
    $hook->set_delivery_url($url);
    $hook->deliver($id);
};
$product = wc_get_product($createWatch('NOTICE-TEST', '50g'));
$product->set_manage_stock(true);
$product->set_stock_quantity(3);
$product->save();
$order = wc_create_order();
$order->set_currency('USD');
$order->add_product($product, 1);
$order->calculate_totals(false);
$order->save();
$emit('order.created', $order->get_id());
$emit('product.updated', $product->get_id());
$order->update_status('failed');
$emit('order.updated', $order->get_id());
echo json_encode(['source' => home_url('/'), 'events' => $events], JSON_THROW_ON_ERROR);
