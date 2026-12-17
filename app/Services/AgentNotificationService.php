<?php

namespace App\Services;

use App\Jobs\SendStoreNotification;
use App\Models\StoreWebhookLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class AgentNotificationService
{
    public function __construct(private StoreOrderEvents $events, private StoreDailyReport $reports, private StoreAlertCases $cases) {}

    public static function routeHash(array $site): ?string
    {
        // Evaluate the optional test window on every call, including long-lived workers.
        if (($site['environment'] ?? null) === 'test' && array_key_exists('notification_until', $site)) {
            $until = filter_var($site['notification_until'], FILTER_VALIDATE_INT);
            if ($until === false || now()->timestamp >= $until) {
                return null;
            }
        }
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
        $this->events->capture($log);
        $day = $log->received_at->setTimezone(config('services.store.report_timezone'))->toDateString();
        $data = $log->payload_json;
        $shop = $log->provider === 'shopify';
        $topic = strtolower($log->topic);
        $id = $data['id'] ?? null;
        if ($shop && $topic === 'inventory_levels/update') {
            $id = $data['inventory_item_id'] ?? null;
            $location = $data['location_id'] ?? null;
            if (! StoreOrderEvents::validId($location)) {
                return;
            }
        }
        if (! StoreOrderEvents::validId($id)) {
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
            $valid = StoreOrderEvents::validMoney($currency, $amount);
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

    public function daily(array $site, string $day): void
    {
        $route = self::routeHash($site);
        if (! $route || DB::table('store_notifications')->where(['route_hash' => $route, 'report_day' => $day, 'kind' => 'daily'])->exists()) {
            return;
        }
        $report = $this->reports->build($site, $route, $day);
        DB::transaction(function () use ($site, $day, $report, $route) {
            $lines = $report['lines'];
            if ($summary = $this->cases->summary($route, $day)) {
                $lines[] = $summary;
            }
            // Another scheduler may have committed a different snapshot during reconciliation.
            $created = $this->record($site, $day, 'daily', $day, implode("\n", $lines), zeroDays: $report['zeroDays']);
            if ($created && $report['warnings']) {
                $card = $this->cases->open($route, $site['name'], $day, $report['warnings']);
                $this->record($site, $day, 'business_alert', $day, $card);
            }
        });
    }

    public function remindOverdue(): void
    {
        foreach (config('services.store.sites') as $site) {
            $route = self::routeHash($site);
            if (! $route) {
                continue;
            }
            $cases = DB::table('store_alert_cases')->where('route_hash', $route);
            StoreAlertTiming::overdue($cases)->chunkById(200, function ($rows) use ($route, $site) {
                $pending = [];
                foreach ($rows as $case) {
                    $kind = StoreAlertTiming::stage($case);
                    if ($kind) {
                        $key = "{$case->id}|{$case->assignment_version}";
                        $pending[hash('sha256', "$route|$kind|$key")] = [$case, $kind, $key];
                    }
                }
                $existing = DB::table('store_notifications')->whereIn('dedupe_key', array_keys($pending))->pluck('dedupe_key');
                foreach (array_diff_key($pending, $existing->flip()->all()) as [$case,$kind,$key]) {
                    $this->record($site, $case->report_day, $kind, $key, StoreAlertTiming::content($case, $kind), case: $case);
                }
            });
        }
    }

    private function record(array $site, string $day, string $kind, string $key, string $content, ?string $currency = null, ?string $amount = null, ?int $zeroDays = null, ?object $case = null): bool
    {
        $route = self::routeHash($site);
        if ($route === null) {
            return false;
        }
        $dedupe = hash('sha256', "$route|$kind|$key");
        try {
            $id = DB::transaction(fn () => DB::table('store_notifications')->insertGetId([
                'store_name' => $site['name'], 'route_hash' => $route, 'dedupe_key' => $dedupe, 'kind' => $kind,
                'case_id' => $case?->id, 'assignment_version' => $case?->assignment_version,
                'report_day' => $day, 'zero_order_days' => $zeroDays, 'content' => $content, 'currency' => $currency, 'amount' => $amount,
                'available_at' => now(), 'dispatched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return false;
        }
        SendStoreNotification::dispatch($id)->afterCommit();

        return true;
    }
}
