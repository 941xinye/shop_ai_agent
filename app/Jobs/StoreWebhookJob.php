<?php

namespace App\Jobs;

use App\Agent\Integrations\StoreRegistry;
use App\Models\StoreWebhookLog;
use App\Services\AgentNotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

class StoreWebhookJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public int $logId) {}

    public function handle(AgentNotificationService $notifications, StoreRegistry $stores): void
    {
        DB::transaction(function () use ($notifications, $stores) {
            $log = StoreWebhookLog::query()->lockForUpdate()->find($this->logId);
            if (! $log || ! $log->verified || $log->processed || ! $log->route_hash) {
                return;
            }
            $site = $stores->find($log->store_name);
            if ($site && $log->route_hash === AgentNotificationService::routeHash($site)) {
                $notifications->dispatchEvent($log, $site);
            }
            $log->update(['processed' => true]);
        });
    }
}
