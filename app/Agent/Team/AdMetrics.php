<?php

namespace App\Agent\Team;

use DomainException;

final class AdMetrics
{
    public const HEADER = ['sku', 'impressions', 'clicks', 'orders', 'spend', 'revenue', 'margin_pct'];

    public function diagnose(array $row): array
    {
        if (count($row) !== 7 || trim((string) $row[0]) === '' || ! mb_check_encoding($row[0], 'UTF-8')) {
            throw new DomainException('列数或 SKU 错误');
        }
        [$sku,$views,$clicks,$orders,$spend,$sales,$margin] = $row;
        foreach ([$views, $clicks, $orders] as $count) {
            if (! preg_match('/^\d{1,9}$/D', $count)) {
                throw new DomainException('计数必须为非负整数');
            }
        }
        foreach ([$spend, $sales, $margin] as $value) {
            if (! preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $value)) {
                throw new DomainException('金额或利润率格式错误');
            }
        }
        if ($margin <= 0 || $margin > 100 || $clicks > $views || $orders > $clicks || ($orders == 0 && $sales > 0)) {
            throw new DomainException('利润率或点击归因数据不一致');
        }
        // Compare in cents and basis points to avoid rounding at break-even.
        $contribution = (int) round($sales * 100) * (int) round($margin * 100);
        $cost = (int) round($spend * 100) * 10000;
        $rate = $margin / 100;
        $ctr = $views > 0 ? $clicks / $views : null;
        $roas = $spend > 0 ? $sales / $spend : null;
        $enough = $clicks >= config('team.ads.minimum_clicks');
        $priority = 'P1';
        $actions = [];
        if ($views > 0 && $ctr < config('team.ads.minimum_ctr')) {
            $actions[] = '复核主图与受众匹配度';
        }
        if ($orders == 0) {
            $actions[] = '检查商品页与转化路径';
        }
        if ($enough && $spend > 0 && $contribution < $cost) {
            $priority = 'P0';
            $actions[] = '低于盈亏线，建议收紧预算';
        } elseif ($enough && ! $actions && $roas !== null && $contribution >= round($cost * config('team.ads.scale_margin'))) {
            $priority = 'P2';
            $actions[] = '达到目标，建议小幅放量并复测';
        } else {
            $actions[] = $enough ? '观察并优化投放' : '样本不足，继续采样';
        }

        return compact('sku', 'priority', 'actions') + ['ctr' => $ctr, 'roas' => $roas, 'acos' => $sales > 0 ? $spend / $sales : null,
            'break_even_roas' => 1 / $rate, 'break_even_acos' => $rate, 'max_cpc' => $clicks > 0 ? $sales * $rate / $clicks : null];
    }
}
