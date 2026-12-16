<?php

namespace App\Jobs;

use App\Agent\Integrations\FeishuClient;
use App\Agent\Integrations\StoreRegistry;
use App\Agent\Team\ListingChange;
use App\Agent\Team\ListingReview;
use App\Agent\Team\ListingReviewCard;
use DomainException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessListingReview implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $id, public string $expected, public int $noticeAttempt = 1) {}

    public function handle(ListingReview $reviews, ListingChange $change, StoreRegistry $stores, FeishuClient $client): void
    {
        $row = DB::table('listing_reviews')->find($this->id);
        if (! $row || $row->status !== $this->expected) {
            return;
        }
        $task = DB::table('team_tasks')->find($row->task_id);
        $stage = ['requested' => 'preparing', 'approved' => 'checking', 'rollback_requested' => 'checking_rollback'][$row->status] ?? null;
        if ($stage && $this->noticeAttempt > 1) {
            return;
        }
        if (! $stage) {
            $this->notify($task, $row, $client);

            return;
        }
        if (! $reviews->transition($row, $stage, $row->actor)) {
            return;
        }
        $row->status = $stage;
        $rollback = $stage === 'checking_rollback';
        $failure = $rollback ? 'rollback_blocked' : ($stage === 'preparing' ? 'failed' : 'conflict');
        $lock = null;
        try {
            $site = $reviews->site($task->store_name);
            if (! $site || $task->status !== 'succeeded' || $row->site_hash !== ListingReview::siteHash($site)
                || ($stage !== 'preparing' && ! in_array($row->actor, $site['listing_approvers'], true))) {
                throw new DomainException;
            }
            $woo = $stores->wooCommerceFor($task->store_name);
            if ($stage === 'preparing') {
                $draft = $change->draft($task);
                $current = $woo->listingForReview($draft['product']['id']);
                $snapshot = $change->prepare($task, $site, $current, $draft);
                $row->expires_at = now()->addMinutes(15)->toDateTimeString();
                $pending = clone $row;
                $pending->status = 'pending';
                $card = ListingReviewCard::build($task, $pending, $snapshot);
                $response = $client->sendCard($task->chat_id, $card);
                $message = $response['data']['message_id'] ?? null;
                if (! is_string($message) || $message === '') {
                    throw new DomainException;
                }
                $reviews->transition($row, 'pending', $row->actor, ['message_id' => $message, 'expires_at' => $row->expires_at,
                    'snapshot' => Crypt::encryptString(json_encode($snapshot, JSON_THROW_ON_ERROR))]);

                return;
            }

            $snapshot = json_decode(Crypt::decryptString($row->snapshot), true, flags: JSON_THROW_ON_ERROR);
            $lock = Cache::lock('listing:'.hash('sha256', rtrim($site['url'], '/').'|'.$snapshot['id']), 150);
            if (! $lock->get()) {
                throw new DomainException;
            }
            $current = $woo->listingForReview($snapshot['id']);
            if ($current['product']['sku'] !== $task->sku
                || $current['version'] !== ($rollback ? $row->applied_version : $snapshot['version'])
                || (! $rollback && $snapshot !== $change->prepare($task, $site, $current, $change->draft($task)))) {
                throw new DomainException;
            }
            if ($row->expires_at <= now()->toDateTimeString()) {
                $failure = $rollback ? 'rollback_blocked' : 'expired';
                throw new DomainException;
            }
            $writing = $rollback ? 'rolling_back' : 'writing';
            if (! $reviews->transition($row, $writing, $row->actor)) {
                return;
            }
            $row->status = $writing;
            $failure = 'uncertain';
            $target = $snapshot[$rollback ? 'before' : 'after'];
            try {
                $acceptedVersion = $woo->updateListingText($snapshot['id'], $target);
            } finally {
                $stores->clearCache($task->store_name);
            }
            $verified = $woo->listingForReview($snapshot['id']);
            if ($verified['fields'] !== $target || $verified['version'] !== $acceptedVersion
                || $verified['revision'] !== $current['revision']) {
                throw new DomainException;
            }
            $reviews->transition($row, $rollback ? 'rolled_back' : 'applied', $row->actor, $rollback ? [] :
                ['applied_version' => $verified['version'], 'expires_at' => now()->addDay()]);
        } catch (Throwable) {
            $reviews->transition($row, $failure, $row->actor);
        } finally {
            $lock?->release();
        }
        $this->notify($task, DB::table('listing_reviews')->find($row->id), $client);
    }

    private function notify(object $task, object $row, FeishuClient $client): void
    {
        try {
            $card = ListingReviewCard::build($task, $row);
            if ($row->message_id) {
                $client->updateCard($row->message_id, $card);
            } else {
                $client->replyCard($task->batch_no ? $task->card_message_id : $task->message_id, $card);
            }
        } catch (Throwable) {
            // Never resubmit a store update because a notification failed.
            DB::table('listing_review_events')->insert(['review_id' => $row->id, 'actor' => 'system',
                'status' => 'notice_failed', 'created_at' => now()]);
            if ($row->message_id && $this->noticeAttempt < 3) {
                self::dispatch($row->id, $row->status, $this->noticeAttempt + 1)
                    ->onQueue(config('team.queue'))->delay($this->noticeAttempt === 1 ? 15 : 60);
            }
        }
    }
}
