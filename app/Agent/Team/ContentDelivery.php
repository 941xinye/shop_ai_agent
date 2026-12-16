<?php

namespace App\Agent\Team;

use App\Jobs\NotifyContentStep;
use App\Jobs\RunContentStep;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ContentDelivery
{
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

    private static function enqueue(object $job): void
    {
        DB::afterCommit(function () use ($job) {
            try {
                Bus::dispatch($job);
            } catch (Throwable $e) {
                // The durable step remains eligible for the scheduled recovery scan.
                report($e);
            }
        });
    }

    public function recover(ContentTasks $tasks): void
    {
        $cutoff = now()->subMinutes(5);
        DB::table('team_subtasks as s')->join('team_tasks as t', 't.id', '=', 's.task_id')
            ->select('s.*')->where('s.status', 'pending')
            ->where(fn ($q) => $q->whereNull('s.dispatched_at')->orWhere('s.dispatched_at', '<=', $cutoff))
            ->where(fn ($q) => $q->where(['s.agent' => 'voc', 't.status' => 'pending'])
                ->orWhere(fn ($q) => $q->where(['s.agent' => 'geo', 't.status' => 'running'])
                    ->whereExists(fn ($voc) => $voc->from('team_subtasks as v')->whereColumn('v.task_id', 's.task_id')->where(['v.agent' => 'voc', 'v.status' => 'succeeded']))))
            ->eachById(function ($step) {
                if (DB::table('team_subtasks')->where('id', $step->id)->where('status', 'pending')->where('dispatched_at', $step->dispatched_at)->update(['dispatched_at' => now()])) {
                    self::enqueue(new RunContentStep($step->task_id, $step->agent));
                }
            }, 100, 's.id', 'id');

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
