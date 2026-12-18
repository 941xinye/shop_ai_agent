<?php

use App\Agent\EnvironmentSetup\EnvironmentCredentialVault;
use App\Agent\Integrations\StoreRegistry;
use App\Agent\Team\ArticleReview;
use App\Agent\Team\ContentDelivery;
use App\Agent\Team\ContentTasks;
use App\Agent\Team\ListingReview;
use App\Agent\Team\TeamArtifacts;
use App\Jobs\SendStoreNotification;
use App\Jobs\StoreWebhookJob;
use App\Models\StoreWebhookLog;
use App\Services\AgentNotificationService;
use App\Services\QueueAlerts;
use App\Services\StoreDailyReport;
use App\Services\StoreOrderEvents;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn (): int => app(EnvironmentCredentialVault::class)->purgeExpired())->everyMinute();
Schedule::command('ops:queue-health --monitor')->everyMinute()->withoutOverlapping(5);

Artisan::command('ops:queue-alert-test {--send : 向运维群发送一组演练卡片}', function (QueueAlerts $alerts) {
    if (! $this->option('send')) {
        $this->line('未发送。确认群配置后使用 --send 发送一条演练告警和一条恢复卡片。');

        return 0;
    }
    $since = now()->timestamp;
    foreach ([false, true] as $recovered) {
        $stage = $recovered ? '恢复' : '告警';
        try {
            $alerts->drill($recovered, $since);
            $this->info("演练{$stage}已收到飞书回执。");
        } catch (Throwable $e) {
            $this->error("演练{$stage}未确认，请检查群 ID、应用权限与网络。".get_class($e));

            return 1;
        }
    }

    return 0;
})->purpose('验证飞书运维群告警及恢复投递，不改变实际巡检状态');
Schedule::command('site-clone:prune')->everyFifteenMinutes();

Artisan::command('team:recover', function (ContentDelivery $delivery, ContentTasks $tasks, ListingReview $reviews, ArticleReview $articles) {
    $delivery->recover($tasks);
    $reviews->recover();
    $articles->recover();
})->purpose('Recover stalled content tasks and Feishu notifications');
Schedule::command('team:recover')->everyMinute()->withoutOverlapping(10);
Artisan::command('team:prune-orphans', function () {
    TeamArtifacts::pruneOrphans();
})->purpose('Remove unindexed output of terminated content steps');
Schedule::command('team:prune-orphans')->hourly()->withoutOverlapping();

Artisan::command('store:notify-recover', function () {
    $cutoff = now()->subMinutes(5);
    StoreWebhookLog::query()->whereNotNull('route_hash')->where('verified', true)->where('processed', false)
        ->where('dispatched_at', '<=', $cutoff)->eachById(function ($log) use ($cutoff) {
            if (StoreWebhookLog::query()->whereKey($log->id)->where('processed', false)
                ->where('dispatched_at', '<=', $cutoff)->update(['dispatched_at' => now()])) {
                StoreWebhookJob::dispatch($log->id);
            }
        });
    DB::table('store_notifications')->where('status', 'sending')->where('updated_at', '<=', $cutoff)
        ->eachById(function ($row) {
            DB::table('store_notifications')->where('id', $row->id)->where('status', 'sending')->where('attempts', $row->attempts)
                ->update(['status' => $row->attempts >= SendStoreNotification::LIMIT ? 'failed' : 'pending', 'last_error' => 'timeout', 'dispatched_at' => null, 'updated_at' => now()]);
        });
    DB::table('store_notifications')->where('status', 'pending')->where('available_at', '<=', now())
        ->where(fn ($query) => $query->whereNull('dispatched_at')->orWhere('dispatched_at', '<=', $cutoff))->eachById(function ($row) {
            if (DB::table('store_notifications')->where('id', $row->id)->where('status', 'pending')
                ->where('dispatched_at', $row->dispatched_at)->update(['dispatched_at' => now(), 'updated_at' => now()])) {
                SendStoreNotification::dispatch($row->id);
            }
        });
})->purpose('Recover pending store webhooks and Feishu deliveries');
Schedule::command('store:notify-recover')->everyMinute()->withoutOverlapping(10);

Artisan::command('store:alert-remind', function (AgentNotificationService $notifications) {
    $notifications->remindOverdue();
})->purpose('Queue overdue store alert reminders and escalations');
Schedule::command('store:alert-remind')->everyFiveMinutes()->withoutOverlapping(10);

Artisan::command('store:report-backfill', function (StoreOrderEvents $events) {
    $logs = StoreWebhookLog::query()->where('verified', true)->where('processed', true)->whereNotNull('route_hash');
    foreach ($logs->lazyById(200) as $log) {
        DB::transaction(fn () => $events->capture($log), 3);
    }
})->purpose('Rebuild order metrics from verified processed webhooks without sending notifications');

Artisan::command('store:report-preview {store} {day}', function (StoreRegistry $stores, StoreDailyReport $reports) {
    $site = $stores->find($this->argument('store'));
    $day = $this->argument('day');
    if (! $site || ! ($route = AgentNotificationService::routeHash($site)) || ! CarbonImmutable::canBeCreatedFromFormat($day, 'Y-m-d') || CarbonImmutable::parse($day)->toDateString() !== $day) {
        $this->error('请检查站点通知配置及日期 YYYY-MM-DD。');

        return 1;
    }
    $report = $reports->build($site, $route, $day, true);
    foreach (array_merge($report['lines'], $report['warnings']) as $line) {
        $this->line($line);
    }

    return 0;
})->purpose('Preview daily metrics and all order differences without sending notifications');

Artisan::command('store:daily', function (AgentNotificationService $notifications) {
    $today = now(config('services.store.report_timezone'))->startOfDay();
    $yesterday = $today->copy()->subDay();
    foreach (config('services.store.sites') as $site) {
        $route = AgentNotificationService::routeHash($site);
        if (! $route) {
            continue;
        }
        $days = DB::table('store_notifications')->where('route_hash', $route)->where('kind', '!=', 'daily')
            ->where('report_day', '>=', $today->copy()->subDays(7)->toDateString())
            ->where('report_day', '<', $yesterday->toDateString())->select('report_day')
            ->union(DB::table('store_order_events')->where('route_hash', $route)
                ->where('report_day', '>=', $today->copy()->subDays(7)->toDateString())
                ->where('report_day', '<', $yesterday->toDateString())->select('report_day'))
            ->orderBy('report_day')->pluck('report_day');
        foreach ($days->push($yesterday->toDateString()) as $date) {
            $start = $today->copy()->setDateFrom($date);
            // A late job anywhere in the baseline can change the trend or the alert decision.
            if (StoreWebhookLog::query()->where('route_hash', $route)->where('verified', true)->where('processed', false)
                ->where('received_at', '>=', $start->copy()->subDays(7)->utc())->where('received_at', '<', $start->copy()->addDay()->utc())->exists()) {
                continue;
            }
            $notifications->daily($site, $date);
        }
    }
})->purpose('Queue previous-day Feishu store reports and recent missing reports');
$daily = Schedule::command('store:daily')->timezone(config('services.store.report_timezone'))->cron('0 9-23 * * *')->withoutOverlapping(30);
// Catch a missed morning run without waiting a full hour. Share the hourly lock.
Schedule::command('store:daily')->timezone(config('services.store.report_timezone'))->dailyAt('09:15')
    ->createMutexNameUsing($daily->mutexName())->withoutOverlapping(30);
