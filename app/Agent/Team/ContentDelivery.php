<?php

namespace App\Agent\Team;

use App\Jobs\NotifyContentStep;
use App\Jobs\RefreshTeamCard;
use App\Jobs\RunContentStep;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ContentDelivery
{
    public static function queueCard(int $taskId, string $command, bool $query = false): void
    {
        $id = DB::table('team_card_deliveries')->insertOrIgnore([
            'task_id' => $taskId, 'command_id' => $command, 'reply_to' => $query ? $command : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($id) {
            $delivery = DB::table('team_card_deliveries')->where('command_id', $command)->value('id');
            self::enqueue(new RefreshTeamCard($delivery));
        }
    }

    public static function queueStep(int $taskId, string $agent): void
    {
        DB::table('team_subtasks')->where(['task_id' => $taskId, 'agent' => $agent])->update(['dispatched_at' => now()]);
        self::enqueue(new RunContentStep($taskId, $agent));
    }

    public static function queueNotification(int $taskId, string $agent): void
    {
        DB::table('team_subtasks')->where(['task_id' => $taskId, 'agent' => $agent])->update([
            'notification_status' => 'pending', 'notification_at' => now(),
        ]);
        self::enqueue(new NotifyContentStep($taskId, $agent));
    }

    public static function enqueue(object $job): void
    {
        DB::afterCommit(function () use ($job) {
            try {
                Bus::dispatch($job->onQueue(config('team.queue')));
            } catch (Throwable $e) {
                // The durable step remains eligible for the scheduled recovery scan.
                report($e);
            }
        });
    }

    public function recover(ContentTasks $tasks): void
    {
        $cutoff = now()->subMinutes(5);
        DB::table('team_card_deliveries')->whereIn('status', ['pending', 'sending'])->where('updated_at', '<=', $cutoff)
            ->eachById(function ($row) {
                $retry = $row->attempts < RefreshTeamCard::MAX_ATTEMPTS;
                $claimed = DB::table('team_card_deliveries')->where('id', $row->id)->where('status', $row->status)
                    ->where('updated_at', $row->updated_at)->update(['status' => $retry ? 'pending' : 'failed', 'updated_at' => now()]);
                if ($claimed && $retry) {
                    self::enqueue(new RefreshTeamCard($row->id));
                }
            });
        DB::table('team_subtasks')->select('task_id')->distinct()->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('dispatched_at')->orWhere('dispatched_at', '<=', $cutoff))
            ->eachById(function ($step) {
                TeamTaskBus::recover($step->task_id);
            }, 100, 'task_id');

        // A lost worker may already have incurred model costs. Never replay a running generation.
        DB::table('team_subtasks')->where('status', 'running')->where('started_at', '<=', now()->subMinutes(10))
            ->eachById(function ($step) use ($tasks) {
                // Pre-migration jobs had no owner token. Claim only the expired legacy row.
                if ($step->run_token === null) {
                    $step->run_token = (string) Str::uuid();
                    DB::table('team_subtasks')->where('id', $step->id)->where('status', 'running')
                        ->whereNull('run_token')->update(['run_token' => $step->run_token]);
                }
                $tasks->stop($step->task_id, '任务超时，请重新提交。', $step->agent, $step->run_token);
            });

        DB::table('team_subtasks')->whereIn('notification_status', ['pending', 'sending'])->where('notification_at', '<=', $cutoff)
            ->eachById(function ($step) {
                $retry = $step->notification_attempts < NotifyContentStep::MAX_ATTEMPTS;
                $claimed = DB::table('team_subtasks')->where('id', $step->id)->where('notification_status', $step->notification_status)
                    ->where('notification_at', $step->notification_at)
                    ->update(['notification_status' => $retry ? 'pending' : 'failed', 'notification_at' => now()]);
                if ($claimed && $retry) {
                    self::enqueue(new NotifyContentStep($step->task_id, $step->agent));
                }
            });
    }
}
