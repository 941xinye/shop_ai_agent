<?php

namespace App\Agent\Team;

use App\Agent\Integrations\StoreRegistry;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TaskCenter
{
    private const STATES = ['pending' => '排队中', 'running' => '执行中', 'succeeded' => '已完成', 'failed' => '失败', 'cancelled' => '已取消'];

    private const PAGE_SIZE = 5;

    public function __construct(private StoreRegistry $stores) {}

    public function handle(string $command, string $args, array $owner, string $message): string
    {
        $tasks = DB::table('team_tasks')->where($owner);
        if ($command === '任务中心') {
            return $this->listing($tasks, $args);
        }
        $task = $tasks->where('task_no', $args)->first();
        if (! $task) {
            return '未找到当前会话中由你发起的任务。';
        }

        return $command === '任务详情' ? $this->detail($task) : $this->retry($task, $owner, $message);
    }

    private function listing(Builder $query, string $args): string
    {
        if (! preg_match('/^(?:(排队中|执行中|已完成|失败|已取消)\s*)?([1-9]\d{0,5})?$/uD', $args, $matches)) {
            return '用法「任务中心 [状态] [页码]」，状态可选 '.implode('、', self::STATES);
        }
        $filter = $matches[1] ?? '';
        if ($filter !== '') {
            $query->where('status', array_search($filter, self::STATES, true));
        }
        $page = (int) ($matches[2] ?? 1);
        $tasks = $query->orderByDesc('id')->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE + 1)
            ->get(['id', 'task_no', 'store_name', 'sku', 'status', 'error', 'batch_no']);
        if ($tasks->isEmpty()) {
            return '当前会话的这一页没有符合条件的任务。';
        }
        $steps = DB::table('team_subtasks')->whereIn('task_id', $tasks->pluck('id'))->get(['task_id', 'status'])->groupBy('task_id');
        $lines = ["我的任务 · 第 $page 页"];
        foreach ($tasks->take(self::PAGE_SIZE) as $task) {
            $items = $steps->get($task->id, collect());
            $progress = $items->where('status', 'succeeded')->count().'/'.$items->count();
            $lines[] = "$task->store_name / $task->sku · ".self::STATES[$task->status]." $progress\n$task->task_no"
                .($task->batch_no ? " · $task->batch_no" : '').($task->error ? "\n".Str::limit($task->error, 100) : '');
        }
        if ($tasks->count() > self::PAGE_SIZE) {
            $lines[] = '下一页「任务中心 '.($filter !== '' ? $filter.' ' : '').($page + 1).'」';
        }
        $lines[] = '发送「任务详情 T开头的任务号」查看步骤、产物和费用。';

        return implode("\n", $lines);
    }

    private function detail(object $task): string
    {
        $steps = DB::table('team_subtasks')->where('task_id', $task->id)->orderBy('step_no')->get(['id', 'agent', 'status', 'notification_status']);
        $lines = ["$task->task_no · ".self::STATES[$task->status], "$task->store_name / $task->sku"];
        if ($task->batch_no) {
            $lines[] = "批次状态 $task->batch_no";
        }
        if ($task->retry_of) {
            $lines[] = "原任务 $task->retry_of";
        }
        if ($task->supplement_of) {
            $lines[] = "补充自 $task->supplement_of";
        }
        $article = DB::table('article_reviews')->where('task_id', $task->id)->first();
        if ($article) {
            $lines[] = ArticleReview::summary($task->task_no, $article);
        }
        $lines[] = '已完成步骤 '.$steps->where('status', 'succeeded')->count().'/'.$steps->count();
        foreach ($steps as $step) {
            $lines[] = strtoupper($step->agent).' · '.self::STATES[$step->status].($step->notification_status === 'failed' ? ' · 通知失败' : '');
        }
        if ($task->error) {
            $lines[] = Str::limit($task->error, 500);
        }
        $ids = $steps->pluck('id')->all();
        $lines[] = TeamUsage::summary($ids);
        $files = DB::table('team_artifacts')->whereIn('subtask_id', $ids)->orderBy('path')->get(['path', 'meta_json']);
        if ($files->isNotEmpty()) {
            $lines[] = "服务器产物 storage/app/team/$task->task_no/";
            foreach ($files as $file) {
                $lines[] = Str::after($file->path, $task->task_no.'/').' · '.(json_decode($file->meta_json, true)['bytes'] ?? '?').' B';
            }
        }
        if (in_array($task->status, ['pending', 'running'], true)) {
            $lines[] = "取消任务 $task->task_no";
        } elseif (in_array($task->status, ['failed', 'cancelled'], true)) {
            $child = DB::table('team_tasks')->where('retry_of', $task->task_no)->value('task_no');
            $lines[] = $child ? "重试记录 $child" : ($this->retryBlocker($task) ?? "重试任务 $task->task_no\n重新执行可能产生模型费用。");
        }
        $lines[] = "任务状态 $task->task_no";

        return implode("\n", $lines);
    }

    private function retryBlocker(object $task): ?string
    {
        if (! $task->batch_no && (ReviewSource::isUrl($task->reviews) || trim($task->reviews) === '')) {
            return '原链接或输入已清理，请重新发送内容矩阵指令。';
        }
        $site = $this->stores->find($task->store_name);
        if ((! $task->batch_no && ! $task->input_site_hash) || ! ProductBatch::matchesSite($task, $site)) {
            return '站点已变更或原任务缺少站点记录，请核对后重新提交。';
        }

        return null;
    }

    private function retry(object $task, array $owner, string $message): string
    {
        if ($message === '' || ! in_array($task->status, ['failed', 'cancelled'], true)) {
            return '仅支持重试失败或已取消的任务。';
        }
        $existing = DB::table('team_tasks')->where($owner)->where('retry_of', $task->task_no);
        if ($number = (clone $existing)->value('task_no')) {
            return $this->receipt($task, $number);
        }
        if ($blocked = $this->retryBlocker($task)) {
            return $blocked;
        }
        // A unique parent plus the inbound message ID protects against concurrent retries.
        $number = 'T'.Str::ulid();
        try {
            DB::transaction(function () use ($task, $owner, $message, $number) {
                $plan = $task->batch_no ? json_decode($task->plan_json, true, flags: JSON_THROW_ON_ERROR) : TeamLeadAgent::initialPlan();
                $id = DB::table('team_tasks')->insertGetId($owner + [
                    'task_no' => $number, 'retry_of' => $task->task_no, 'message_id' => $message,
                    'batch_no' => $task->batch_no ? 'B'.Str::ulid() : null, 'input_site_hash' => $task->input_site_hash,
                    'store_name' => $task->store_name, 'sku' => $task->sku, 'locale' => $task->locale,
                    'reviews' => $task->reviews, 'created_at' => now(), 'updated_at' => now(),
                ]);
                TeamTaskBus::install($id, $plan);
                TeamTaskBus::dispatchReadySubtasks($id);
            });
        } catch (UniqueConstraintViolationException $e) {
            $number = $existing->value('task_no');
            if (! $number) {
                throw $e;
            }
        }

        return $this->receipt($task, $number);
    }

    private function receipt(object $task, string $number): string
    {
        return "原任务 $task->task_no\n重试任务号 $number\n任务详情 $number";
    }
}
