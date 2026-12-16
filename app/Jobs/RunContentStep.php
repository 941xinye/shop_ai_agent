<?php

namespace App\Jobs;

use App\Agent\Team\ContentDelivery;
use App\Agent\Team\ContentTasks;
use App\Agent\Team\ContentWriter;
use App\Agent\Team\ProductHealth;
use App\Agent\Team\TeamArtifacts;
use App\Agent\Team\TeamLeadAgent;
use App\Agent\Team\TeamTaskBus;
use DomainException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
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

    public function handle(ContentWriter $writer, ContentTasks $tasks, TeamLeadAgent $lead): void
    {
        $this->token ??= (string) Str::uuid();
        $task = DB::transaction(function () {
            $task = DB::table('team_tasks')->lockForUpdate()->find($this->taskId);
            if (! $task || ! in_array($task->status, ['pending', 'running'], true)) {
                return null;
            }
            $steps = $this->steps()->get()->keyBy('step_no');
            $step = $steps->firstWhere('agent', $this->agent);
            if (! $step || ! TeamTaskBus::ready($step, $steps)) {
                return null;
            }
            if (! $this->steps()->where('agent', $this->agent)->where('status', 'pending')->update([
                'status' => 'running', 'started_at' => now(), 'updated_at' => now(),
                'run_token' => $this->token, 'attempts' => DB::raw('attempts + 1'),
            ])) {
                return null;
            }
            DB::table('team_tasks')->where('id', $this->taskId)->update(['status' => 'running', 'updated_at' => now()]);

            $task->running_step_id = $step->id;

            return $task;
        });
        if (! $task) {
            return;
        }
        try {
            $active = fn () => DB::table('team_tasks')->where('id', $this->taskId)->where('status', 'running')->exists();
            if (! $active()) {
                return;
            }
            if (in_array($this->agent, ['lead', 'voc'], true)) {
                $writer->verifySite($task);
            }
            $output = Context::scope(fn () => match ($this->agent) {
                'lead' => $lead->plan($task),
                'voc' => $writer->analyze($task->fetch_url ? Crypt::decryptString($task->fetch_url) : $task->reviews, $active),
                'product' => $writer->product($task),
                'health' => $writer->health($task),
                'geo' => $task->batch_no
                    ? $writer->article($task, ['issues' => []], $active, ProductHealth::verifiedProduct($this->result('health')))
                    : $writer->article($task, $this->result('voc'), $active, $this->result('product')),
            }, hidden: ['team_subtask_id' => $task->running_step_id]);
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
            $step = $this->steps()->where('agent', $this->agent)->first();
            TeamArtifacts::save($task, $step, $output);
            if ($this->agent === 'voc') {
                DB::table('team_tasks')->where('id', $this->taskId)->update(['fetch_url' => null]);
            }
            if ($this->agent === 'lead') {
                TeamTaskBus::install($this->taskId, $output);
            }
            $remaining = $this->steps()->where('status', '!=', 'succeeded')->exists();
            if ($remaining) {
                TeamTaskBus::dispatchReadySubtasks($this->taskId);
            } else {
                DB::table('team_tasks')->where('id', $this->taskId)->update($end);
            }

            if ($this->agent !== 'health' || ! $remaining) {
                ContentDelivery::queueNotification($this->taskId, $this->agent);
            }

            return true;
        });
    }

    private function result(string $agent): ?array
    {
        $json = $this->steps()->where('agent', $agent)->where('status', 'succeeded')->value('output_json');

        return $json === null ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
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
