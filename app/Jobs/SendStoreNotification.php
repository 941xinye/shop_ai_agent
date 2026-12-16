<?php

namespace App\Jobs;

use App\Agent\Integrations\FeishuClient;
use App\Agent\Integrations\StoreRegistry;
use App\Services\AgentNotificationService;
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
        [$label,$color] = match ($row->kind) {
            'order' => ['新订单', 'green'],'stock' => ['库存预警', 'orange'],
            'exception' => ['订单异常', 'red'],'daily' => ['经营日报', 'blue'],
        };
        $card = ['header' => ['template' => $color, 'title' => ['tag' => 'plain_text', 'content' => $label.' · '.$row->store_name]],
            'elements' => [['tag' => 'div', 'text' => ['tag' => 'plain_text', 'content' => $row->content]]]];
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
