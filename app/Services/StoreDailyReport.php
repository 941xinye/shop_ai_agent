<?php

namespace App\Services;

use App\Agent\Integrations\StoreRegistry;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

class StoreDailyReport
{
    public function __construct(private StoreRegistry $stores, private StoreBusinessAlerts $alerts, private StoreAlertDiagnosis $diagnosis) {}

    /** @return array{lines: list<string>, warnings: array<string,string>, zeroDays: int} */
    public function build(array $site, string $route, string $day, bool $full = false): array
    {
        $zone = config('services.store.report_timezone');
        $start = CarbonImmutable::parse($day, $zone);
        $previous = $start->subDay()->toDateString();
        $alerts = DB::table('store_notifications')->where(['route_hash' => $route, 'report_day' => $day])
            ->whereIn('kind', ['stock', 'exception'])->selectRaw('kind, count(*) as total')->groupBy('kind')->pluck('total', 'kind');
        $orders = [];
        $counts = ['order' => 0, 'paid' => 0, 'refund' => 0];
        $before = 0;
        $week = 0;
        $unknown = 0;
        $money = $history = [];
        $incompletePayments = $partial = $paid = [];
        $baselineStart = $start->subDays(7)->toDateString();
        $zero = BigDecimal::zero();
        $rows = DB::table('store_order_events')->where('route_hash', $route)
            ->whereBetween('report_day', [$baselineStart, $day]);
        foreach ($rows->lazyById() as $row) {
            $today = $row->report_day === $day;
            if ($row->kind === 'partial') {
                if ($today) {
                    $partial[$row->order_id] = $row->currency ?? '*';
                }

                continue;
            }
            if ($row->kind === 'paid') {
                $paid[$row->order_id] = true;
                if ($today && $row->amount === null) {
                    $incompletePayments[$row->currency ?? '*'] = true;
                }
            }
            if (! $today && $row->kind === 'paid' && $row->amount !== null && BigDecimal::of($row->amount)->isPositive()) {
                $history[$row->currency][$row->report_day] = ($history[$row->currency][$row->report_day] ?? $zero)->plus($row->amount);
            }
            // The comparison window starts one day earlier than the rolling report.
            if ($row->report_day === $baselineStart) {
                continue;
            }
            if ($row->kind === 'order') {
                $week++;
                $before += (int) ($row->report_day === $previous);
                if ($today) {
                    $orders[$row->order_id] = $row;
                }
            }
            if ($today && isset($counts[$row->kind])) {
                $counts[$row->kind]++;
            }
            if ($row->amount === null) {
                $unknown += (int) $today;

                continue;
            }
            $currency = $row->currency;
            $money[$currency] ??= ['order' => $zero, 'paid' => $zero, 'refund' => $zero, 'prior' => $zero, 'week' => $zero];
            if ($today) {
                $money[$currency][$row->kind] = $money[$currency][$row->kind]->plus($row->amount);
            }
            if ($row->kind !== 'order') {
                $delta = BigDecimal::of($row->amount);
                if ($row->kind === 'refund') {
                    $delta = $delta->negated();
                }
                $money[$currency]['week'] = $money[$currency]['week']->plus($delta);
                if ($row->report_day === $previous) {
                    $money[$currency]['prior'] = $money[$currency]['prior']->plus($delta);
                }
            }
        }
        // A full payment supersedes that order's partial snapshot, regardless of job order.
        foreach (array_diff_key($partial, $paid) as $currency) {
            $incompletePayments[$currency] = true;
            $unknown++;
        }
        $stock = $alerts['stock'] ?? 0;
        $exceptions = $alerts['exception'] ?? 0;
        $lines = ["$day · $zone", "新增订单 {$counts['order']} · 低库存 $stock · 异常 $exceptions",
            "付款 {$counts['paid']} 单 · 退款 {$counts['refund']} 笔 · 金额待核对 $unknown 笔",
            sprintf('订单较前日 %+d · 近7日 %d 单', $counts['order'] - $before, $week)];
        ksort($money);
        foreach ($money as $currency => $values) {
            $net = $values['paid']->minus($values['refund']);
            $change = $net->minus($values['prior']);
            $lines[] = "订单额 $currency {$values['order']} · 实收 {$values['paid']} · 退款 {$values['refund']} · 净额 $net";
            $lines[] = '净额较前日 '.($change->isPositive() ? '+' : '').$change." · 近7日净额 {$values['week']}";
        }
        [$summary,$platformCount,$missing] = $this->reconcile($site, $start, $orders, $full);
        $lines[] = $summary;
        $zeroDays = $this->alerts->zeroDays($route, $previous, $platformCount === 0 && ! $orders);
        $warnings = $this->alerts->warnings($money, $history, $incompletePayments, array_keys($missing), $zeroDays);
        if ($warnings) {
            $warnings = $this->diagnosis->explain($warnings, $route, $start, $missing, $full);
        }
        $lines[] = '实收按首次确认全额付款的订单金额统计，缺失金额不计，趋势仅含已记录数据。平台按创建日核对，跨日可能产生差异。';

        return compact('lines', 'warnings', 'zeroDays');
    }

    /** @return array{string, int|null, array<int|string,list<string>>} */
    private function reconcile(array $site, CarbonImmutable $start, array $orders, bool $full): array
    {
        try {
            $provider = $this->stores->reportProvider($site);
            if (! $provider) {
                return ['平台未核对（缺少接口配置或 HTTPS）', null, []];
            }
            $seen = $missing = $different = [];
            foreach ($provider->reportOrders($start->utc(), $start->addDay()->utc()) as $row) {
                $id = $row['id'] ?? null;
                $currency = $row['currency'] ?? null;
                $amount = $row[$site['driver'] === 'shopify' ? 'total_price' : 'total'] ?? null;
                if (! StoreOrderEvents::validId($id) || isset($seen[$id]) || ! StoreOrderEvents::validMoney($currency, $amount)) {
                    return ['平台核对未完成（订单数据异常）', null, []];
                }
                $seen[$id] = true;
                $local = $orders[$id] ?? null;
                if (! $local) {
                    $missing[$id] = StoreOrderEvents::products($row['line_items'] ?? []);
                } elseif ($local->amount === null || $currency !== $local->currency || ! BigDecimal::of($amount)->isEqualTo($local->amount)) {
                    $different[] = $id;
                }
                unset($orders[$id]);
            }
        } catch (Throwable) {
            return ['平台核对未完成（接口失败或分页不完整）', null, []];
        }
        $parts = ['平台订单 '.count($seen)];
        foreach (['疑似漏报' => array_keys($missing), '币种或金额差异' => $different, '仅回调' => array_keys($orders)] as $label => $ids) {
            $parts[] = $label.' '.count($ids).($ids ? ' ['.implode(',', $full ? $ids : array_slice($ids, 0, 10)).(! $full && count($ids) > 10 ? '…' : '').']' : '');
        }

        return [implode(' · ', $parts), count($seen), $missing];
    }
}
