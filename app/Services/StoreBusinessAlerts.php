<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

class StoreBusinessAlerts
{
    public function zeroDays(string $route, string $previous, bool $empty): int
    {
        if (! $empty) {
            return 0;
        }

        return 1 + (int) DB::table('store_notifications')->where([
            'route_hash' => $route, 'kind' => 'daily', 'report_day' => $previous,
        ])->value('zero_order_days');
    }

    public function warnings(array $money, array $history, array $incompletePayments, array $missing, int $zeroDays): array
    {
        $rules = config('services.store.alerts');
        $drop = max(1, min(100, $rules['sales_drop_percent']));
        $refundLimit = max(1, $rules['refund_percent']);
        $warnings = [];
        if ($missing) {
            $ids = implode(',', array_slice($missing, 0, 10)).(count($missing) > 10 ? '…' : '');
            $warnings['missing'] = '订单疑似漏报 '.count($missing)." 单 [$ids]，请核对跨日回调及队列积压。";
        }
        if ($zeroDays === max(1, $rules['zero_days'])) {
            $warnings['zero'] = "连续 $zeroDays 天零订单，平台及回调均无新增，请检查流量和结账流程。";
        }
        foreach ($money as $currency => $values) {
            if (isset($incompletePayments['*']) || isset($incompletePayments[$currency])) {
                continue;
            }
            $paid = $values['paid'];
            $refund = $values['refund'];
            $days = $history[$currency] ?? [];
            // Compare without rounding the average or the percentage at the threshold.
            if (! $missing && count($days) >= 3) {
                $total = BigDecimal::sum(...array_values($days));
                $difference = $total->minus($paid->multipliedBy(7));
                if ($difference->multipliedBy(100)->isGreaterThanOrEqualTo($total->multipliedBy($drop))) {
                    $average = $total->dividedBy(7, max(2, $total->getScale()), RoundingMode::HalfUp);
                    $rate = $this->percent($difference, $total);
                    $warnings["sales:$currency"] = "销售骤降 {$currency}，实收 {$paid}，前7日日均 {$average}，下降 {$rate}。请检查流量和付款成功率。";
                }
            }
            if ($refund->isPositive() && $refund->multipliedBy(100)->isGreaterThanOrEqualTo($paid->multipliedBy($refundLimit))) {
                $detail = $paid->isZero() ? "无实收，退款 $refund" : $this->percent($refund, $paid)."（退款 $refund / 实收 {$paid}）";
                $warnings["refund:$currency"] = "退款率异常 $currency {$detail}，请核对退款原因及跨日退款。";
            }
        }

        return $warnings;
    }

    private function percent(BigDecimal $value, BigDecimal $total): string
    {
        return $value->multipliedBy(100)->dividedBy($total, 1, RoundingMode::HalfUp).'%';
    }
}
