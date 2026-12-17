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
if (! empty($daily)) {
    $product = wc_get_product(wc_get_product_id_by_sku('TEST'));
    if (! $product) {
        throw new RuntimeException('Missing TEST product');
    }
    $days = [];
    $publish = static function ($topic, $order, $day) use ($emit, &$days) {
        $emit($topic, $order->get_id());
        $days[] = $day;
    };
    $make = static function ($day) use ($product) {
        $order = wc_create_order();
        $order->set_currency('USD');
        $order->set_date_created(strtotime("2026-12-$day 04:00:00 UTC"));
        $order->add_product($product, 1, ['subtotal' => '20.00', 'total' => '20.00']);
        $order->calculate_totals(false);
        $order->save();

        return $order;
    };
    $refund = static function ($order, $amount) {
        $result = wc_create_refund(['order_id' => $order->get_id(), 'amount' => $amount, 'reason' => $amount === '20.00' ? '物流延迟 13812345678' : '破损', 'refund_payment' => false]);
        if (is_wp_error($result)) {
            throw new RuntimeException($result->get_error_message());
        }
    };
    foreach (range(10, 16) as $day) {
        $order = $make($day);
        $publish('order.created', $order, $day);
        $order->payment_complete();
        $publish('order.updated', $order, $day);
        if ($day === 15) {
            $refund($order, '2.10');
            $publish('order.updated', $order, 15);
            $refund($order, '3.20');
            $publish('order.updated', $order, 16);
        }
        if ($day === 16) {
            $refund($order, '20.00');
            $publish('order.updated', $order, 16);
        }
    }
    $pending = $make(16);
    $publish('order.created', $pending, 16);
    $cancel = $make(16);
    $publish('order.created', $cancel, 16);
    $cancel->update_status('cancelled');
    $publish('order.updated', $cancel, 16);
    $missing = $make(16)->get_id();
    $productId = $product->get_id();
    echo json_encode(compact('events', 'days', 'missing', 'productId'), JSON_THROW_ON_ERROR);
    exit;
}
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
