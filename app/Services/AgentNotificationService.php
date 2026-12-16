<?php

namespace App\Services;

use App\Jobs\SendStoreNotification;
use App\Models\StoreWebhookLog;
use Brick\Math\BigDecimal;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class AgentNotificationService
{
    public static function routeHash(array $site): ?string
    {
        $origin = match ($site['driver'] ?? null) {
            'shopify' => $site['domain'] ?? '',
            'woocommerce' => $site['url'] ?? '',
            default => '',
        };
        $chat = $site['notification_chat_id'] ?? '';
        if (! $origin || empty($site['webhook_secret']) || ! preg_match('/^oc_[a-zA-Z0-9_-]+$/D', $chat)) {
            return null;
        }

        return hash('sha256', serialize([$site['driver'], $site['name'], rtrim($origin, '/'), $chat]));
    }

    public function dispatchEvent(StoreWebhookLog $log, array $site): void
    {
        $day = $log->received_at->setTimezone(config('services.store.report_timezone'))->toDateString();
        $data = $log->payload_json;
        $shop = $log->provider === 'shopify';
        $topic = strtolower($log->topic);
        $id = $data['id'] ?? null;
        if ($shop && $topic === 'inventory_levels/update') {
            $id = $data['inventory_item_id'] ?? null;
            $location = $data['location_id'] ?? null;
            if (! $this->validId($location)) {
                return;
            }
        }
        if (! $this->validId($id)) {
            return;
        }
        if ($shop ? $topic === 'inventory_levels/update' : in_array($topic, ['product.updated', 'product.created', 'woocommerce_product_updated'], true)) {
            $quantity = $data[$shop ? 'available' : 'stock_quantity'] ?? null;
            $limit = max(0, (int) ($site['low_stock_threshold'] ?? config('services.store.low_stock_threshold')));
            if (! is_int($quantity) && ! is_string($quantity)) {
                return;
            }
            $quantity = filter_var($quantity, FILTER_VALIDATE_INT);
            if ($quantity === false || $quantity > $limit) {
                return;
            }
            $item = $shop ? "库存项 $id · 库位 $location" : "商品 $id";
            $this->record($site, $day, 'stock', "$day|$item", "$item\n库存 $quantity · 预警阈值 $limit");

            return;
        }

        $created = $shop ? in_array($topic, ['orders/create', 'orders/paid'], true) : in_array($topic, ['order.created', 'woocommerce_order_created', 'woocommerce_order_paid'], true);
        $updated = $shop ? in_array($topic, ['orders/updated', 'orders/cancelled'], true) : in_array($topic, ['order.updated', 'woocommerce_order_updated'], true);
        if (! $created && ! $updated) {
            return;
        }
        if ($created) {
            $amount = $data[$shop ? 'total_price' : 'total'] ?? null;
            $currency = $data['currency'] ?? null;
            $valid = is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency)
                && (is_string($amount) || is_int($amount)) && preg_match('/^\d{1,24}(?:\.\d{1,12})?$/D', (string) $amount);
            $total = $valid ? "$currency $amount" : '金额待核对';
            $this->record($site, $day, 'order', (string) $id, "订单 $id · $total", $valid ? $currency : null, $valid ? (string) $amount : null);
        }
        $status = $topic === 'orders/cancelled' ? 'cancelled' : ($data[$shop ? 'financial_status' : 'status'] ?? null);
        $reason = match ($status) {
            'failed' => '支付失败','cancelled' => '已取消','refunded' => '已退款',
            'partially_refunded' => '部分退款','voided' => '付款已作废',default => null,
        };
        if ($reason) {
            $this->record($site, $day, 'exception', "$id|$status", "订单 $id · $reason");
        }
    }

    private function validId(mixed $id): bool
    {
        return (is_string($id) || is_int($id)) && preg_match('/^[1-9]\d{0,23}$/D', (string) $id);
    }

    public function daily(array $site, string $day): void
    {
        $route = self::routeHash($site);
        if (! $route || DB::table('store_notifications')->where(['route_hash' => $route, 'report_day' => $day, 'kind' => 'daily'])->exists()) {
            return;
        }
        $counts = ['order' => 0, 'stock' => 0, 'exception' => 0];
        $totals = [];
        $missing = 0;
        $rows = DB::table('store_notifications')->where(['route_hash' => $route, 'report_day' => $day])->whereIn('kind', array_keys($counts));
        foreach ($rows->lazyById() as $row) {
            $counts[$row->kind]++;
            if ($row->kind === 'order') {
                if ($row->currency === null) {
                    $missing++;

                    continue;
                }
                $totals[$row->currency] = ($totals[$row->currency] ?? BigDecimal::zero())->plus($row->amount);
            }
        }
        ksort($totals);
        $lines = [$day.' · '.config('services.store.report_timezone'), "新增订单 {$counts['order']} · 低库存 {$counts['stock']} · 异常 {$counts['exception']}"];
        foreach ($totals as $currency => $total) {
            $lines[] = "$currency $total";
        }
        $lines[] = "按收到的事件去重，金额缺失 $missing 笔，未扣退款。";
        $this->record($site, $day, 'daily', $day, implode("\n", $lines));
    }

    private function record(array $site, string $day, string $kind, string $key, string $content, ?string $currency = null, ?string $amount = null): void
    {
        $route = self::routeHash($site);
        $dedupe = hash('sha256', "$route|$kind|$key");
        try {
            $id = DB::transaction(fn () => DB::table('store_notifications')->insertGetId([
                'store_name' => $site['name'], 'route_hash' => $route, 'dedupe_key' => $dedupe, 'kind' => $kind,
                'report_day' => $day, 'content' => $content, 'currency' => $currency, 'amount' => $amount,
                'available_at' => now(), 'dispatched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return;
        }
        SendStoreNotification::dispatch($id)->afterCommit();
    }
}
