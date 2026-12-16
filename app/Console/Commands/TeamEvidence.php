<?php

namespace App\Console\Commands;

use App\Agent\Team\TeamUsage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

class TeamEvidence extends Command
{
    protected $signature = 'team:evidence {task}';

    protected $description = '导出任务、计量与商品审批回滚时间线，供真人验收核对';

    public function handle(): int
    {
        $task = DB::table('team_tasks')->where('task_no', $this->argument('task'))->first();
        if (! $task) {
            $this->error('未找到任务');

            return self::FAILURE;
        }
        $steps = DB::table('team_subtasks')->where('task_id', $task->id)->orderBy('step_no')->get(['id', 'agent', 'status', 'finished_at']);
        $events = DB::table('listing_review_events as e')->join('listing_reviews as r', 'r.id', '=', 'e.review_id')
            ->where('r.task_id', $task->id)->orderBy('e.id')->get(['e.review_id', 'e.status', 'e.created_at']);
        $this->output->writeln(json_encode([
            'task' => $task->task_no, 'store' => $task->store_name, 'sku' => $task->sku, 'status' => $task->status,
            'has_card' => ! empty($task->card_message_id), 'started' => $task->created_at, 'finished' => $task->finished_at,
            'duration_seconds' => $task->finished_at && $task->created_at ? strtotime($task->finished_at) - strtotime($task->created_at) : null,
            'steps' => $steps, 'usage' => TeamUsage::summary($steps->pluck('id')->all()), 'review_events' => $events,
            'notice' => '数据库记录不能证明真人操作，需另附飞书截图与店铺回读结果。',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
