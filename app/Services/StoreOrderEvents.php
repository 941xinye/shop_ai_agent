<?php

namespace App\Services;

use App\Models\StoreWebhookLog;
use Illuminate\Support\Facades\DB;

class StoreOrderEvents
{
    public static function validId(mixed $id): bool
    {
        return (is_string($id) || is_int($id)) && preg_match('/^[1-9]\d{0,23}$/D', (string) $id);
    }

    public static function validMoney(mixed $currency, mixed $amount): bool
    {
        return is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency)
            && (is_string($amount) || is_int($amount)) && preg_match('/^\d{1,24}(?:\.\d{1,12})?$/D', (string) $amount);
    }

    private function hasPaidDate(mixed $date): bool
    {
        return is_string($date) && preg_match(
            '/^(\d{4})-(\d{2})-(\d{2})[T ](?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)?$/D',
            $date, $parts
        )
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    public function capture(StoreWebhookLog $log): void
    {
        $data = $log->payload_json;
        $shop = $log->provider === 'shopify';
        $topic = strtolower($log->topic);
        $standalone = $shop && $topic === 'refunds/create';
        $order = $data[$standalone ? 'order_id' : 'id'] ?? null;
        if (! self::validId($order)) {
            return;
        }
        $base = ['log_id' => $log->getKey(), 'route_hash' => $log->route_hash, 'order_id' => (string) $order,
            'report_day' => $log->received_at->copy()->setTimezone(config('services.store.report_timezone'))->toDateString()];
        if ($standalone) {
            $this->shopifyRefund($base, $data);

            return;
        }
        $created = $shop ? in_array($topic, ['orders/create', 'orders/paid'], true) : in_array($topic, ['order.created', 'woocommerce_order_created', 'woocommerce_order_paid'], true);
        if (! $created && ! in_array($topic, $shop ? ['orders/updated', 'orders/cancelled'] : ['order.updated', 'woocommerce_order_updated'], true)) {
            return;
        }
        $base['products'] = self::products($data['line_items'] ?? []);
        $currency = $data['currency'] ?? null;
        $total = $data[$shop ? 'total_price' : 'total'] ?? null;
        $status = $data[$shop ? 'financial_status' : 'status'] ?? null;
        if ($created) {
            $this->record($base, 'order', $currency, $total);
        }
        $paid = $shop ? $topic === 'orders/paid' || $status === 'paid'
            : $topic === 'woocommerce_order_paid' || $this->hasPaidDate($data['date_paid_gmt'] ?? null) || $this->hasPaidDate($data['date_paid'] ?? null);
        if ($paid) {
            $this->record($base, 'paid', $currency, $total);
        } elseif ($status === 'partially_paid') {
            $this->record($base, 'partial', $currency, null);
        }
        $refunds = $data['refunds'] ?? [];
        if (! is_array($refunds) || (! $refunds && in_array($status, ['refunded', 'partially_refunded'], true))) {
            $this->record($base, 'review', null, null);

            return;
        }
        foreach ($refunds as $refund) {
            if ($shop) {
                $this->shopifyRefund($base, (array) $refund);
            } else {
                $value = $refund['total'] ?? null;
                if (is_int($value) || is_string($value)) {
                    $value = preg_replace('/^-/', '', (string) $value);
                }
                $this->record($base, 'refund', $currency, $value, $refund['id'] ?? null, (array) $refund);
            }
        }
    }

    private function shopifyRefund(array $base, array $refund): void
    {
        $transactions = $refund['transactions'] ?? [];
        if (! is_array($transactions) || ! $transactions) {
            $this->record($base, 'review', null, null);

            return;
        }
        foreach ($transactions as $tx) {
            if (($tx['kind'] ?? null) === 'refund' && ($tx['status'] ?? null) === 'success') {
                $this->record($base, 'refund', $tx['currency'] ?? null, $tx['amount'] ?? null, $tx['id'] ?? null, $refund);
            }
        }
    }

    /** @return list<string> */
    public static function products(mixed $lines): array
    {
        $ids = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            $id = $line['line_item']['product_id'] ?? $line['product_id'] ?? null;
            if (self::validId($id)) {
                $ids[$id] = (string) $id;
            }
        }

        return array_values($ids);
    }

    private function record(array $base, string $kind, mixed $currency, mixed $amount, mixed $reference = '0', array $refund = []): void
    {
        if ($kind === 'refund' && ! self::validId($reference)) {
            $kind = 'review';
            $reference = '0';
            $amount = null;
        }
        $valid = self::validMoney($currency, $amount);
        $key = ['route_hash' => $base['route_hash'], 'order_id' => $base['order_id'], 'kind' => $kind, 'reference' => (string) $reference];
        $knownCurrency = is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency);
        $values = ['report_day' => $base['report_day'], 'currency' => $knownCurrency ? $currency : null, 'amount' => $valid ? (string) $amount : null];
        $values['amount_log_id'] = $valid ? $base['log_id'] : null;
        $products = $base['products'] ?? [];
        $items = self::products($refund['refund_line_items'] ?? $refund['line_items'] ?? []);
        $reason = StoreAlertDiagnosis::reason($refund['reason'] ?? $refund['note'] ?? null);
        $evidence = array_filter(compact('products', 'items', 'reason'));
        $values['evidence'] = $evidence ? json_encode($evidence, JSON_THROW_ON_ERROR) : null;
        $table = DB::table('store_order_events');
        if ($table->insertOrIgnore($key + $values)) {
            return;
        }

        // A later snapshot may supply missing refund lines or a reason. Never count it twice.
        $existing = $table->where($key)->lockForUpdate()->firstOrFail();
        $changes = [];
        if ($existing->report_day > $base['report_day']) {
            $changes['report_day'] = $base['report_day'];
        }
        // Workers may run out of order. The first valid receipt wins, including during replay.
        $earlier = $valid && ($existing->amount_log_id === null || $base['log_id'] < $existing->amount_log_id);
        if ($earlier) {
            $changes += ['currency' => $currency, 'amount' => (string) $amount, 'amount_log_id' => $base['log_id']];
        }
        $prior = json_decode($existing->evidence ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (($earlier && $evidence) || array_diff_key($evidence, $prior)) {
            $changes['evidence'] = json_encode($earlier ? $evidence + $prior : $prior + $evidence, JSON_THROW_ON_ERROR);
        }
        if ($changes) {
            $table->update($changes);
        }
    }
}
