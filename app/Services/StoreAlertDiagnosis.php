<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class StoreAlertDiagnosis
{
    private const REASONS = [
        '破损' => ['/破损|损坏|\b(?:damaged?|broken)\b/iu', '查看签收照片，核对包装和运输批次'],
        '物流延迟' => ['/物流延迟|配送超时|未收到货|late delivery|not received|shipping delay/iu', '查承运商轨迹，对照承诺送达日'],
        '尺码不符' => ['/尺码|大小不合|wrong size|too (?:small|large)|size mismatch/iu', '核对所选规格与尺码表'],
        '错发漏发' => ['/错发|漏发|wrong item|missing item/iu', '核对拣货记录和出库清单'],
        '重复扣款' => ['/重复扣款|charged twice|duplicate charge/iu', '核对支付流水和已退金额，避免重复退款'],
        '质量问题' => ['/质量问题|故障|defective|quality issue/iu', '核对同批次售后记录和质检结果'],
    ];

    public static function reason(mixed $text): ?string
    {
        if (! is_string($text)) {
            return null;
        }
        foreach (self::REASONS as $label => [$pattern]) {
            if (preg_match($pattern, $text)) {
                return $label;
            }
        }

        return null;
    }

    /** Only use deduplicated facts from this destination and the report's own time window. */
    public function explain(array $warnings, string $route, CarbonImmutable $start, array $missing, bool $full): array
    {
        $day = $start->toDateString();
        $limit = $full ? null : 3;
        $products = $refunds = $counts = $unpaid = $paid = $recent = [];
        $rows = DB::table('store_order_events')->where('route_hash', $route)
            ->whereBetween('report_day', [$start->subDays(7)->toDateString(), $day])
            ->where(function ($query) use ($day) {
                $query->where('kind', 'paid')->orWhere(function ($today) use ($day) {
                    $today->where('report_day', $day)->whereIn('kind', ['order', 'refund']);
                });
            });
        foreach ($rows->lazyById() as $row) {
            $today = $row->report_day === $day;
            $currency = $row->currency;
            $id = $row->order_id;
            $data = json_decode($row->evidence ?? '{}', true);
            $ids = $data['products'] ?? [];
            if ($ids) {
                $products[$id] = $ids;
            }
            if ($row->kind === 'refund' && $today && isset($warnings["refund:$currency"]) && $row->amount !== null) {
                $refunds[$currency][] = [$row, $data];
            }
            if ($row->kind === 'order' && $today) {
                $unpaid[$currency][$id] = true;
            }
            if ($row->kind !== 'paid') {
                continue;
            }
            $paid[$id] = true;
            foreach ($ids as $product) {
                $counts[$currency][$product] ??= [0, 0];
                $counts[$currency][$product][(int) $today]++;
                if (! $today) {
                    $recent[$product] = ($recent[$product] ?? 0) + 1;
                }
            }
        }

        foreach ($warnings as $key => $warning) {
            $lines = [$warning];
            [$type,$currency] = array_pad(explode(':', $key), 2, null);
            if ($type === 'missing') {
                foreach (array_slice($missing, 0, $limit, true) as $id => $ids) {
                    $lines[] = "订单 #$id · ".$this->items($ids, $limit);
                }
                $lines[] = '先按订单号查平台投递记录和验签结果，确认缺失后重放原回调，勿重复建单。';
            } elseif ($type === 'zero') {
                arsort($recent);
                $sample = $recent ? '优先用近期成交商品 #'.array_key_first($recent) : '选一件在售商品';
                $lines[] = $sample.' 测试结账，检查可售库存、配送区域与支付入口。若流程正常，再对比各渠道访问量。';
            } elseif ($type === 'refund') {
                array_push($lines, ...$this->refundLines($refunds[$currency] ?? [], $products, $limit));
            } else {
                $pending = array_diff_key($unpaid[$currency] ?? [], $paid);
                if ($pending) {
                    $samples = [];
                    foreach (array_slice(array_keys($pending), 0, $limit) as $id) {
                        $samples[] = "订单 #$id · ".$this->items($products[$id] ?? [], $limit);
                    }
                    $lines[] = '当日新单未见付款回调（'.implode('、', $samples).'），先核对取消状态与支付网关失败码。';
                }
                $drops = [];
                foreach ($counts[$currency] ?? [] as $product => [$prior,$current]) {
                    if ($prior > $current * 7) {
                        $drops[$product] = $prior - $current * 7;
                    }
                }
                arsort($drops);
                foreach (array_keys(array_slice($drops, 0, $limit, true)) as $product) {
                    [$prior,$current] = $counts[$currency][$product];
                    $average = BigDecimal::of($prior)->dividedBy(7, 1, RoundingMode::HalfUp);
                    $lines[] = "商品 #$product 关联付款单从日均 $average 降至 {$current}，请查缺货时间、详情页访问和加购率。";
                }
                if (! $drops && ! $pending) {
                    $lines[] = '未定位到下降商品，按渠道对比客单价、折扣和结账转化率。';
                }
            }
            $warnings[$key] = implode("\n", $lines);
        }

        return $warnings;
    }

    private function items(array $ids, ?int $limit): string
    {
        return $ids ? '商品 #'.implode('、#', array_slice($ids, 0, $limit)).($limit && count($ids) > $limit ? '…' : '') : '商品待核对';
    }

    private function refundLines(array $rows, array $products, ?int $limit): array
    {
        usort($rows, static fn ($a, $b) => BigDecimal::of($b[0]->amount)->compareTo($a[0]->amount));
        $lines = [];
        foreach (array_slice($rows, 0, $limit) as [$row,$data]) {
            $items = isset($data['items']) ? '退款'.$this->items($data['items'], $limit)
                : '订单'.$this->items($products[$row->order_id] ?? [], $limit).'（退款商品未确认）';
            $reason = $data['reason'] ?? null;
            $action = isset(self::REASONS[$reason]) ? '原因线索 '.$reason.'，'.self::REASONS[$reason][1] : '原因待核对，请查原单退款备注和售后记录';
            $lines[] = "订单 #{$row->order_id} · 流水 #{$row->reference} · {$row->currency} {$row->amount} · $items · {$action}。";
        }
        if (count($rows) > count($lines)) {
            $lines[] = '仅列金额最高的三笔，完整清单见日报预览。';
        }

        return $lines;
    }
}
