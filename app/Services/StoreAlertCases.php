<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StoreAlertCases
{
    private const COMMAND = '/^(未解决异常|异常列表|异常统计|异常详情|认领异常|转派异常|处理异常|标记已处理)(?:\s+(.*))?$/usD';

    public static function matches(string $text): bool
    {
        return (bool) preg_match(self::COMMAND, $text);
    }

    private const PAGE_SIZE = 5;

    private const USAGE = '用法「未解决异常 [页码]」「异常列表 [未解决|待认领|处理中|我的|超时|已处理] [页码]」「异常详情 A1」「认领异常 A1」「转派异常 A1 @新负责人」「异常统计 7」「处理异常 A1 处理结果」。';

    public function open(string $route, string $store, string $day, array $warnings): string
    {
        $lines = [$day];
        foreach ($warnings as $rule => $details) {
            $key = ['route_hash' => $route, 'report_day' => $day, 'rule' => $rule];
            DB::table('store_alert_cases')->insertOrIgnore($key + [
                'store_name' => $store, 'details' => $details, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $case = DB::table('store_alert_cases')->where($key)->lockForUpdate()->firstOrFail();
            $lines[] = "A{$case->id} · {$case->details}";
            $example ??= "A{$case->id}";
        }
        $lines[] = "在本群发送「认领异常 {$example}」，核实后发送「处理异常 {$example} 处理结果」。输入「未解决异常」查看进度。";

        return implode("\n", $lines);
    }

    public function summary(string $route, string $day): ?string
    {
        $summary = DB::table('store_alert_cases')->where('route_hash', $route)->where('report_day', '<', $day)
            ->whereNull('resolved_at')->selectRaw('count(*) as total, count(assignee) as claimed, min(report_day) as oldest')->first();

        if (! $summary->total) {
            return null;
        }
        $waiting = $summary->total - $summary->claimed;

        return "此前未解决异常 {$summary->total} 项 · 待认领 $waiting · 处理中 {$summary->claimed} · 最早 {$summary->oldest}\n发送「未解决异常」查看。";
    }

    public function command(string $text, string $chat, string $user, string $messageId, ?string $target): ?string
    {
        if (! preg_match(self::COMMAND, $text, $matches)) {
            return null;
        }
        $routes = [];
        foreach (config('services.store.sites') as $site) {
            $operators = $site['alert_operators'] ?? config('services.store.alert_operators');
            if (($site['notification_chat_id'] ?? null) === $chat && ($operators === [] || (is_array($operators) && in_array($user, $operators, true)))
                && ($route = AgentNotificationService::routeHash($site))) {
                $routes[$route] = $site;
            }
        }
        if (! $routes || ! preg_match('/^ou_[a-zA-Z0-9_-]{1,125}$/D', $user)) {
            return '当前会话或用户无权操作经营异常。';
        }
        $cases = DB::table('store_alert_cases')->whereIn('route_hash', array_keys($routes));
        $action = $matches[1];
        $args = trim($matches[2] ?? '');
        if ($action === '异常统计') {
            return StoreAlertTiming::stats($cases, $args);
        }
        if (in_array($action, ['未解决异常', '异常列表'], true)) {
            return $this->listing($cases, $user, $action === '未解决异常' ? '未解决 '.$args : $args);
        }
        if (! preg_match('/^[Aa]([1-9]\d{0,17})(?:\s+(.+))?$/usD', $args, $parts)) {
            return self::USAGE;
        }
        $id = (int) $parts[1];
        $result = trim($parts[2] ?? '');
        $cases->where('id', $id);
        if ($action === '转派异常') {
            if ($result !== '' || ! is_string($target) || ! preg_match('/^ou_[a-zA-Z0-9_-]{1,125}$/D', $target)) {
                return '请发送「转派异常 A1 @新负责人」，用飞书选择一名群成员。';
            }

            return $this->transfer($cases, $routes, $user, $target, $messageId);
        }
        if ($action === '异常详情') {
            $case = $cases->first();

            return $result !== '' ? self::USAGE : ($case ? $this->detail($case, $user) : '本群未找到该异常。');
        }
        $claim = $action === '认领异常';
        if ($claim && $result !== '') {
            return self::USAGE;
        }
        if (! $claim && (mb_strlen($result) > 500 || ! preg_match('/[^\s\p{C}]/u', $result) || preg_match('/^处理结果(?:\s*\/|$)/uD', $result))) {
            return '请填写实际处理结果（1 至 500 字），请勿包含客户隐私。';
        }
        // Include ownership and state in the write so even simultaneous claims have one winner.
        $open = (clone $cases)->whereNull('resolved_at');
        if ($claim) {
            if ($open->whereNull('assignee')->update(['assignee' => $user, 'claimed_at' => now(), 'updated_at' => now()])) {
                return "A{$id} 认领成功。完成后发送「处理异常 A{$id} 处理结果」。";
            }
        } else {
            // Open IDs are case-sensitive even on case-insensitive database collations.
            $snapshot = (clone $open)->first(['assignee', 'assignment_version']);
            if ($snapshot?->assignee === $user && $open->where('assignee', $user)
                ->where('assignment_version', $snapshot->assignment_version)->update(['result' => $result, 'resolved_at' => now(), 'updated_at' => now()])) {
                return "A{$id} 已处理，结果已记录。发送「异常详情 A{$id}」查看。";
            }
        }
        $case = $cases->first();

        return match (true) {
            ! $case => '本群未找到该异常。',
            $case->resolved_at !== null => "A{$id} 已处理，原结果保留。",
            ! $case->assignee => "请先认领异常 A{$id}。",
            $case->assignee === $user => "A{$id} 已由你认领。",
            $claim => "A{$id} 已由其他人认领。",
            default => '仅认领人可以提交处理结果。',
        };
    }

    private function transfer(Builder $cases, array $routes, string $user, string $target, string $messageId): string
    {
        return DB::transaction(function () use ($cases, $routes, $user, $target, $messageId) {
            $case = (clone $cases)->lockForUpdate()->first();
            if (! $case) {
                return '本群未找到该异常。';
            }
            $site = $routes[$case->route_hash];
            $operators = $site['alert_operators'] ?? config('services.store.alert_operators');
            $leads = (array) ($site['alert_supervisors'] ?? config('services.store.alert_supervisors'));
            if ($case->resolved_at || ! $case->assignee) {
                return $case->resolved_at ? '异常已处理，不能转派。' : '请先认领异常。';
            }
            if ($case->assignee !== $user && ! in_array($user, $leads, true)) {
                return '仅负责人或值班主管可转派。';
            }
            if ($operators && ! in_array($target, $operators, true)) {
                return '该成员无权处理此站点异常。';
            }
            if ($target === $case->assignee) {
                return '该成员已经是负责人。';
            }
            $hash = hash('sha256', $messageId);
            if (DB::table('store_alert_transfers')->where('message_hash', $hash)->exists()) {
                return '这条转派指令已处理。';
            }
            $changed = $cases->whereNull('resolved_at')->where('assignment_version', $case->assignment_version)
                ->update(['assignee' => $target, 'assignment_version' => $case->assignment_version + 1, 'updated_at' => now()]);
            if (! $changed) {
                return '异常状态已变更，请重新查看。';
            }
            DB::table('store_alert_transfers')->insert(['case_id' => $case->id, 'message_hash' => $hash,
                'actor' => $user, 'previous_owner' => $case->assignee, 'new_owner' => $target, 'created_at' => now()]);

            return "A{$case->id} 转派成功，负责人尾号 ".substr($target, -6)."。处理时限仍从首次认领计算。发送「异常详情 A{$case->id}」查看。";
        });
    }

    private function listing(Builder $cases, string $user, string $args): string
    {
        if (! preg_match('/^(未解决|待认领|处理中|我的|超时|已处理)?\s*([1-9]\d{0,4})?$/uD', $args, $parts)) {
            return self::USAGE;
        }
        $filter = ($parts[1] ?? '') ?: '未解决';
        $page = (int) ($parts[2] ?? 1);
        if ($filter === '已处理') {
            $cases->whereNotNull('resolved_at')->orderByDesc('resolved_at')->orderByDesc('id');
        } else {
            $cases->whereNull('resolved_at')->orderBy('report_day')->orderBy('id');
            match ($filter) {
                '待认领' => $cases->whereNull('assignee'),
                '处理中' => $cases->whereNotNull('assignee'),
                '我的' => $cases->getConnection()->getDriverName() === 'mysql'
                    ? $cases->whereRaw('BINARY assignee = ?', [$user])
                    : $cases->where('assignee', $user),
                '超时' => StoreAlertTiming::overdue($cases),
                default => null,
            };
        }
        $rows = $cases->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE + 1)->get();
        if ($rows->isEmpty()) {
            return '本群这一页没有符合条件的异常。';
        }
        $lines = ["经营异常 · $filter · 第 $page 页"];
        foreach ($rows->take(self::PAGE_SIZE) as $case) {
            $lines[] = $this->title($case, $user)."\n".Str::limit(Str::before($case->details, "\n"), 100);
        }
        if ($rows->count() > self::PAGE_SIZE) {
            $lines[] = "下一页「异常列表 $filter ".($page + 1).'」';
        }
        $lines[] = '发送「异常详情 编号」查看诊断及处理记录。';

        return implode("\n", $lines);
    }

    private function title(object $case, string $user): string
    {
        $status = $case->resolved_at ? '已处理' : ($case->assignee ? '处理中' : '待认领');
        $owner = $case->assignee ? ($case->assignee === $user ? ' · 我' : ' · 经办人尾号 '.substr($case->assignee, -6)) : '';

        if (StoreAlertTiming::stage($case)) {
            $status .= '（超时）';
        }

        return "A{$case->id} · {$case->store_name} · {$case->report_day} · {$status}{$owner}";
    }

    private function detail(object $case, string $user): string
    {
        $zone = config('services.store.report_timezone');
        $time = static fn ($value) => CarbonImmutable::parse($value)->setTimezone($zone)->format('Y-m-d H:i');
        $lines = [$this->title($case, $user), $case->details, '创建 '.$time($case->created_at)." ($zone)"];
        if ($case->claimed_at) {
            $lines[] = '认领 '.$time($case->claimed_at);
        }
        if ($case->assignment_version) {
            $lines[] = "转派 {$case->assignment_version} 次，最近记录如下";
            foreach (DB::table('store_alert_transfers')->where('case_id', $case->id)->latest('id')->limit(5)->get() as $transfer) {
                $lines[] = $time($transfer->created_at).' · '.substr($transfer->previous_owner, -6).' → '.substr($transfer->new_owner, -6).' · 操作人尾号 '.substr($transfer->actor, -6);
            }
        }
        if ($stage = StoreAlertTiming::stage($case)) {
            $lines[] = StoreAlertTiming::LABELS[$stage][0];
        }
        if ($case->resolved_at) {
            $lines[] = '完成 '.$time($case->resolved_at)."\n处理结果 · ".$case->result;
        } elseif (! $case->assignee) {
            $lines[] = "认领异常 A{$case->id}";
        } elseif ($case->assignee === $user) {
            $lines[] = "结案请发送「处理异常 A{$case->id} 处理结果」\n转派请发送「转派异常 A{$case->id} @新负责人」";
        }

        return implode("\n", $lines);
    }
}
