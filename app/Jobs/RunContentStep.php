<?php

namespace App\Jobs;

use App\Agent\Team\ContentDelivery;
use App\Agent\Team\ContentTasks;
use App\Agent\Team\ContentWriter;
use DomainException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class RunContentStep implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public bool $failOnTimeout = true;

    public ?string $token = null;

    public function __construct(public int $taskId, public string $agent)
    {
        $this->token = (string) Str::uuid();
    }

    public function handle(ContentWriter $writer, ContentTasks $tasks): void
    {
        $this->token ??= (string) Str::uuid();
        $task = DB::transaction(function () {
            $task = DB::table('team_tasks')->lockForUpdate()->find($this->taskId);
            if (! $task || $task->status !== ($this->agent === 'voc' ? 'pending' : 'running')) {
                return null;
            }
            if ($this->agent === 'geo' && ! $this->steps()->where('agent', 'voc')->where('status', 'succeeded')->exists()) {
                return null;
            }
            if (! $this->steps()->where('agent', $this->agent)->where('status', 'pending')->update([
                'status' => 'running', 'started_at' => now(), 'updated_at' => now(),
                'run_token' => $this->token, 'attempts' => DB::raw('attempts + 1'),
            ])) {
                return null;
            }
            DB::table('team_tasks')->where('id', $this->taskId)->update(['status' => 'running', 'updated_at' => now()]);

            return $task;
        });
        if (! $task) {
            return;
        }
        try {
            if ($this->agent === 'voc') {
                $output = $writer->analyze($task->reviews);
            } else {
                $voc = $this->steps()->where('agent', 'voc')->value('output_json');
                $output = $writer->article(
                    $task,
                    json_decode($voc, true, 512, JSON_THROW_ON_ERROR),
                    fn () => DB::table('team_tasks')->where('id', $this->taskId)->where('status', 'running')->exists(),
                );
            }
        } catch (DomainException $e) {
            $tasks->stop($this->taskId, $e->getMessage(), $this->agent, $this->token);

            return;
        }
        DB::transaction(function () use ($output) {
            $task = DB::table('team_tasks')->lockForUpdate()->find($this->taskId);
            if ($task->status !== 'running') {
                return false;
            }
            $end = ['finished_at' => now(), 'updated_at' => now(), 'status' => 'succeeded'];
            $owned = $this->steps()->where('agent', $this->agent)->where('status', 'running')->where('run_token', $this->token);
            if (! $owned->update($end + ['output_json' => json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)])) {
                return false;
            }
            if ($this->agent === 'voc') {
                ContentDelivery::queueStep($this->taskId, 'geo');
            } else {
                DB::table('team_tasks')->where('id', $this->taskId)->update($end);
            }

            ContentDelivery::queueNotification($this->taskId, $this->agent);

            return true;
        });
    }

    private function steps(): Builder
    {
        return DB::table('team_subtasks')->where('task_id', $this->taskId);
    }

    public function failed(?Throwable $exception): void
    {
        app(ContentTasks::class)->stop($this->taskId, '执行失败，请检查模型与店铺连接后重新提交。', $this->agent, $this->token);
    }
}
