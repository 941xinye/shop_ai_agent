<?php

namespace App\Agent\Team;

use App\Agent\Integrations\StoreRegistry;
use App\Jobs\ProcessListingReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ListingReview
{
    public function __construct(private StoreRegistry $stores) {}

    public function site(string $name): ?array
    {
        $site = $this->stores->find($name);
        if (($site['driver'] ?? '') !== 'woocommerce' || ($site['environment'] ?? '') !== 'test'
            || ! str_starts_with($site['url'] ?? '', 'https://') || empty($site['consumer_key']) || empty($site['consumer_secret'])
            || empty($site['listing_approvers']) || ! is_array($site['listing_approvers'])) {
            return null;
        }

        return $site;
    }

    public static function siteHash(array $site): string
    {
        return hash('sha256', $site['name'].'|'.rtrim($site['url'], '/'));
    }

    public function action(array $value, string $actor, string $chat, string $message): array
    {
        $denied = ['toast' => ['type' => 'error', 'content' => '审批不可用、已处理或无操作权限。']];
        if ($chat === '' || $message === '' || in_array($actor, ['', 'unknown'], true) || ! is_string($value['id'] ?? null)) {
            return $denied;
        }

        return DB::transaction(function () use ($value, $actor, $chat, $message, $denied) {
            $action = $value['action'];
            if ($action === 'listing_request') {
                $task = DB::table('team_tasks')->where('task_no', $value['id'])->lockForUpdate()->first();
                if (! $task || $task->status !== 'succeeded' || $task->chat_id !== $chat || $task->requester_id !== $actor
                    || $task->card_message_id !== $message || ! ($site = $this->site($task->store_name))
                    || ! ProductBatch::matchesSite($task, $site)) {
                    return $denied;
                }
                $output = DB::table('team_subtasks')->where(['task_id' => $task->id, 'agent' => 'geo', 'status' => 'succeeded'])->value('output_json');
                $draft = json_decode($output ?? '{}', true);
                if (! isset($draft['product']['id']) || ($draft['brief']['ready_for_downstream'] ?? false) !== true) {
                    return $denied;
                }
                $previous = DB::table('listing_reviews')->where('task_id', $task->id)->lockForUpdate()->get();
                foreach ($previous as $prior) {
                    if ($prior->status === 'pending' && $prior->expires_at <= now()->toDateTimeString()) {
                        if (! $this->transition($prior, 'expired', 'system')) {
                            return $denied;
                        }
                    } elseif (! in_array($prior->status, ['expired', 'failed', 'conflict'], true)) {
                        return $denied;
                    }
                }
                $id = (string) Str::uuid();
                DB::table('listing_reviews')->insert(['id' => $id, 'task_id' => $task->id, 'status' => 'requested',
                    'site_hash' => self::siteHash($site), 'actor' => $actor, 'expires_at' => now()->addMinutes(15),
                    'created_at' => now(), 'updated_at' => now()]);
                $this->audit($id, 'requested', $actor);
                $next = 'requested';
            } else {
                $id = $value['id'];
                $row = DB::table('listing_reviews')->where('id', $id)->lockForUpdate()->first();
                $task = $row ? DB::table('team_tasks')->find($row->task_id) : null;
                $site = $task ? $this->site($task->store_name) : null;
                $next = ['listing_approve' => 'approved', 'listing_reject' => 'rejected', 'listing_rollback' => 'rollback_requested'][$action] ?? null;
                if (! $site || ! $next || $task->chat_id !== $chat || $row->message_id !== $message
                    || $row->site_hash !== self::siteHash($site) || ! in_array($actor, $site['listing_approvers'], true)
                    || $row->status !== ($next === 'rollback_requested' ? 'applied' : 'pending')) {
                    return $denied;
                }
                if ($row->expires_at <= now()->toDateTimeString()) {
                    if ($row->status === 'pending') {
                        $this->transition($row, 'expired', 'system');
                    }

                    return $denied;
                }
                if (! $this->transition($row, $next, $actor)) {
                    return $denied;
                }
            }
            ProcessListingReview::dispatch($id, $next)->onQueue(config('team.queue'))->afterCommit();

            return ['toast' => ['type' => 'success', 'content' => $next === 'rejected' ? '已拒绝，不会写入。' : '已受理，请查看审批卡片。']];
        });
    }

    // Never repeat a mutation with an unknown outcome.
    public function recover(): void
    {
        DB::table('listing_reviews')->where('status', 'pending')->where('expires_at', '<=', now())
            ->eachById(function ($row) {
                if ($this->transition($row, 'expired', 'system')) {
                    ProcessListingReview::dispatch($row->id, 'expired')->onQueue(config('team.queue'));
                }
            });
        DB::table('listing_reviews')->whereIn('status', ['requested', 'preparing', 'approved', 'checking', 'writing', 'rollback_requested', 'checking_rollback', 'rolling_back'])
            ->where('updated_at', '<=', now()->subMinutes(5))->eachById(function ($row) {
                $next = match ($row->status) {
                    'writing', 'rolling_back' => 'uncertain',
                    'rollback_requested', 'checking_rollback' => 'rollback_blocked',
                    default => 'failed',
                };
                if ($this->transition($row, $next, 'system')) {
                    ProcessListingReview::dispatch($row->id, $next)->onQueue(config('team.queue'));
                }
            });
    }

    public function transition(object $row, string $next, string $actor, array $changes = []): bool
    {
        return DB::transaction(function () use ($row, $next, $actor, $changes) {
            $changed = DB::table('listing_reviews')->where('id', $row->id)->where('status', $row->status)
                ->update(['status' => $next, 'actor' => $actor, 'updated_at' => now()] + $changes);
            if ($changed) {
                $this->audit($row->id, $next, $actor);
            }

            return (bool) $changed;
        });
    }

    private function audit(string $id, string $state, string $actor): void
    {
        DB::table('listing_review_events')->insert(['review_id' => $id, 'actor' => $actor, 'status' => $state, 'created_at' => now()]);
    }
}
