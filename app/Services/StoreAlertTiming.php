<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

final class StoreAlertTiming
{
    public const LABELS = [
        'claim_due' => ['异常待认领提醒', 'orange'],
        'claim_escalated' => ['未认领升级提醒', 'red'],
        'work_due' => ['异常处理催办', 'orange'],
        'work_escalated' => ['处理超时升级', 'red'],
    ];

    private static function minutes(bool $claimed): int
    {
        return max(1, (int) config($claimed ? 'services.store.alert_work_minutes' : 'services.store.alert_claim_minutes'));
    }

    public static function overdue(Builder $cases): Builder
    {
        return $cases->whereNull('resolved_at')->where(function (Builder $query) {
            $query->where(function (Builder $waiting) {
                $waiting->whereNull('claimed_at')->where('created_at', '<=', now()->subMinutes(self::minutes(false)));
            })->orWhere('claimed_at', '<=', now()->subMinutes(self::minutes(true)));
        });
    }

    public static function stage(object $case): ?string
    {
        if ($case->resolved_at) {
            return null;
        }
        $claimed = $case->claimed_at !== null;
        $start = CarbonImmutable::parse($case->claimed_at ?? $case->created_at);
        $minutes = self::minutes($claimed);
        if ($start->addMinutes($minutes)->isFuture()) {
            return null;
        }

        return ($claimed ? 'work' : 'claim').($start->addMinutes(2 * $minutes)->isFuture() ? '_due' : '_escalated');
    }

    public static function content(object $case, string $kind): string
    {
        $id = "A{$case->id}";
        $start = $case->claimed_at ?? $case->created_at;
        $elapsed = (int) CarbonImmutable::parse($start)->diffInMinutes(now());
        $state = $case->assignee ? "首次认领后 {$elapsed} 分钟仍未处理，请提交处理结果或转派。" : "创建后 {$elapsed} 分钟无人认领，请发送「认领异常 {$id}」。";
        $escalation = str_ends_with($kind, '_escalated') ? "已达两倍时限，请值班主管协调负责人。\n" : '';
        $summary = strtok($case->details, "\n");

        return "{$id} · {$case->report_day}\n{$summary}\n{$escalation}{$state}\n发送「异常详情 {$id}」查看。";
    }

    public static function stats(Builder $cases, string $args): string
    {
        if (! in_array($args, ['', '7', '30'], true)) {
            return '用法「异常统计 7」或「异常统计 30」。';
        }
        $days = (int) ($args ?: 7);
        $now = CarbonImmutable::now();
        $start = $now->setTimezone(config('services.store.report_timezone'))->startOfDay()->subDays($days - 1)->utc();
        $total = $claimed = $done = $claimSeconds = $workSeconds = $lateClaim = $lateWork = $transfers = 0;
        foreach ($cases->whereBetween('created_at', [$start, $now])->select(['id', 'created_at', 'claimed_at', 'resolved_at', 'assignment_version'])->lazyById() as $case) {
            $total++;
            $transfers += $case->assignment_version;
            if (! $case->claimed_at) {
                $lateClaim += (int) (self::stage($case) !== null);

                continue;
            }
            $claimed++;
            $claimTime = CarbonImmutable::parse($case->claimed_at);
            $claimSeconds += CarbonImmutable::parse($case->created_at)->diffInSeconds($claimTime);
            if (! $case->resolved_at) {
                $lateWork += (int) (self::stage($case) !== null);

                continue;
            }
            $done++;
            $workSeconds += $claimTime->diffInSeconds($case->resolved_at);
        }
        $average = static fn ($seconds, $count) => $count ? round($seconds / 60 / $count, 1).' 分钟' : '暂无样本';
        $rate = $total ? sprintf('%.1f%%', 100 * $done / $total) : '暂无样本';

        return implode("\n", [
            "本群近 {$days} 个自然日创建的异常（含今天）",
            "新增 $total · 已处理 $done · 结案率 $rate · 转派 $transfers 次",
            '平均认领 '.$average($claimSeconds, $claimed)."（{$claimed} 项） · 平均处理 ".$average($workSeconds, $done)."（{$done} 项）",
            "当前未认领超时 $lateClaim · 处理超时 $lateWork",
            '发送「异常列表 超时」查看所有日期的超时项。',
        ]);
    }
}
