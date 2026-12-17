<?php

namespace App\Jobs;

use App\Agent\Integrations\FeishuClient;
use App\Agent\Integrations\StoreRegistry;
use App\Services\AgentNotificationService;
use App\Services\StoreAlertTiming;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class SendStoreNotification implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public const LIMIT = 3;

    public function __construct(public int $notificationId) {}

    public function handle(StoreRegistry $stores, FeishuClient $client): void
    {
        $query = DB::table('store_notifications')->where('id', $this->notificationId);
        $row = DB::transaction(function () use ($query) {
            $pending = (clone $query)->where('status', 'pending')->where('available_at', '<=', now())->where('attempts', '<', self::LIMIT);
            $row = (clone $pending)->lockForUpdate()->first();
            if (! $row) {
                return false;
            }
            // Leave a margin before Feishu's one-hour UUID window expires.
            if ($row->first_attempt_at && $row->first_attempt_at <= now()->subMinutes(55)->toDateTimeString()) {
                $pending->update(['status' => 'uncertain', 'last_error' => 'dedupe_window_expired', 'updated_at' => now()]);

                return false;
            }

            $row->attempts++;
            $claimed = $pending->update(['status' => 'sending', 'attempts' => $row->attempts,
                'first_attempt_at' => $row->first_attempt_at ?? now(), 'updated_at' => now()]);

            return $claimed ? $row : null;
        });
        if (! $row) {
            return;
        }
        $query->where('status', 'sending')->where('attempts', $row->attempts);
        $site = $stores->find($row->store_name);
        if (! $site || AgentNotificationService::routeHash($site) !== $row->route_hash) {
            $query->update(['status' => 'skipped', 'last_error' => 'route_changed', 'updated_at' => now()]);

            return;
        }
        $mentions = [];
        if ($row->case_id !== null) {
            $case = DB::table('store_alert_cases')->where(['id' => $row->case_id, 'route_hash' => $row->route_hash, 'assignment_version' => $row->assignment_version])->first();
            if (! $case || StoreAlertTiming::stage($case) !== $row->kind) {
                $query->update(['status' => 'skipped', 'last_error' => 'case_changed', 'updated_at' => now()]);

                return;
            }
            if ($case->assignee) {
                $mentions[] = $case->assignee;
            }
            if (str_ends_with($row->kind, '_escalated')) {
                $mentions = array_merge($mentions, (array) ($site['alert_supervisors'] ?? config('services.store.alert_supervisors')));
            }
        }
        [$label,$color] = StoreAlertTiming::LABELS[$row->kind] ?? match ($row->kind) {
            'business_alert' => ['经营异常预警', 'red'],
            'order' => ['新订单', 'green'],'stock' => ['库存预警', 'orange'],
            'exception' => ['订单异常', 'red'],'daily' => ['经营日报', 'blue'],
        };
        if (($site['environment'] ?? null) === 'test') {
            $label = '【验收测试】'.$label;
        }
        $card = ['header' => ['template' => $color, 'title' => ['tag' => 'plain_text', 'content' => $label.' · '.$row->store_name]],
            'elements' => [['tag' => 'div', 'text' => ['tag' => 'plain_text', 'content' => $row->content]]]];
        $tags = [];
        foreach (array_unique($mentions) as $user) {
            if (is_string($user) && preg_match('/^ou_[a-zA-Z0-9_-]{1,125}$/D', $user)) {
                $tags[] = '<at id='.$user.'></at>';
            }
        }
        if ($tags) {
            $card['elements'][] = ['tag' => 'div', 'text' => ['tag' => 'lark_md', 'content' => implode(' ', $tags)]];
        }
        try {
            $result = $client->sendCard($site['notification_chat_id'], $card, substr($row->dedupe_key, 0, 32));
            $message = $result['data']['message_id'] ?? null;
            if (! is_string($message) || trim($message) === '') {
                throw new RuntimeException('Missing message ID');
            }
        } catch (Throwable $e) {
            $query->update(['status' => $row->attempts >= self::LIMIT ? 'failed' : 'pending', 'last_error' => $e::class,
                'available_at' => now()->addMinutes($row->attempts), 'dispatched_at' => null, 'updated_at' => now()]);

            return;
        }
        $query->update(['status' => 'sent', 'message_id' => $message, 'last_error' => null, 'updated_at' => now()]);
    }
}
