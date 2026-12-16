<?php

namespace App\Jobs;

use App\Agent\Integrations\FeishuClient;
use App\Agent\Team\ContentTasks;
use App\Agent\Team\TeamCard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

class NotifyContentStep implements ShouldQueue
{
    use Queueable;

    public const MAX_ATTEMPTS = 3;

    public int $tries = self::MAX_ATTEMPTS;

    public int $timeout = 60;

    public array $backoff = [15, 60];

    public function __construct(public int $taskId, public string $agent) {}

    public function handle(ContentTasks $tasks, FeishuClient $client): void
    {
        $step = DB::table('team_subtasks')->where(['task_id' => $this->taskId, 'agent' => $this->agent]);
        $claimed = (clone $step)->where('notification_status', 'pending')->where('notification_attempts', '<', self::MAX_ATTEMPTS)
            ->update(['notification_status' => 'sending', 'notification_attempts' => DB::raw('notification_attempts + 1'), 'notification_at' => now()]);
        if (! $claimed) {
            return;
        }
        $attempt = (clone $step)->value('notification_attempts');
        $step->where('notification_status', 'sending')->where('notification_attempts', $attempt);
        try {
            $task = DB::table('team_tasks')->find($this->taskId);
            $progress = ! in_array($this->agent, ['geo', 'health'], true) && (clone $step)->value('status') === 'succeeded';
            if (! $task || $task->status === 'cancelled' || ($progress && $task->status !== 'running')) {
                $step->update(['notification_status' => 'skipped']);

                return;
            }
            if (config('team.cards')) {
                app(TeamCard::class)->deliver($this->taskId);
            } else {
                $client->sendText($task->chat_id, $tasks->summary($this->taskId));
            }
        } catch (Throwable $e) {
            $step->update(['notification_status' => $attempt >= self::MAX_ATTEMPTS ? 'failed' : 'pending', 'notification_error' => get_class($e), 'notification_at' => now()]);
            throw $e;
        }
        $step->update(['notification_status' => 'sent', 'notification_error' => null, 'notification_at' => now()]);
    }
}
