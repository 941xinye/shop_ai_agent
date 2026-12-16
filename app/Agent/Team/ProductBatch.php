<?php

namespace App\Agent\Team;

use App\Agent\Integrations\StoreRegistry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProductBatch
{
    public function __construct(private StoreRegistry $stores) {}

    public static function matchesSite(object $task, ?array $site): bool
    {
        if (empty($task->batch_no)) {
            return empty($task->input_site_hash) || (! empty($site['url']) && ($site['driver'] ?? null) === 'woocommerce'
                && $task->input_site_hash === ListingReview::siteHash($site));
        }
        $plan = json_decode($task->plan_json ?? '{}', true);

        return ($site['driver'] ?? null) === 'woocommerce' && ! empty($site['url'])
            && ($plan['site_hash'] ?? null) === ListingReview::siteHash($site);
    }

    public function create(string $command, string $args, array $owner, string $message): string
    {
        [$store,$list] = array_pad(preg_split('/\s+/u', $args, 2), 2, '');
        $site = $this->stores->find($store);
        $skus = array_values(array_unique(preg_split('/[\s,，]+/u', $list, -1, PREG_SPLIT_NO_EMPTY)));
        if ($message === '' || ($site['driver'] ?? null) !== 'woocommerce' || empty($site['url']) || ! $skus || count($skus) > 10 || array_filter($skus, fn ($sku) => mb_strlen($sku) > 128)) {
            return "请输入「{$command} <WooCommerce 站点> <SKU1> <SKU2>」，每批 1 至 10 个不同 SKU，每个最多 128 字符。";
        }
        $steps = [['step_no' => 1, 'agent' => 'health', 'depends_on' => []]];
        if ($command === '批量草稿') {
            $steps[] = ['step_no' => 2, 'agent' => 'geo', 'depends_on' => [1]];
        }
        $batch = 'B'.Str::ulid();
        try {
            DB::transaction(function () use ($owner, $batch, $message, $skus, $store, $site, $steps) {
                foreach ($skus as $index => $sku) {
                    // The first row claims the unique inbound message for the entire transaction.
                    $id = DB::table('team_tasks')->insertGetId($owner + [
                        'batch_no' => $batch, 'task_no' => 'T'.Str::ulid(),
                        'message_id' => $index === 0 ? $message : "batch:$batch:$index",
                        'store_name' => $store, 'sku' => $sku, 'locale' => $site['locale'] ?? 'en', 'reviews' => '',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    TeamTaskBus::install($id, ['steps' => $steps, 'site_hash' => ListingReview::siteHash($site)]);
                    TeamTaskBus::dispatchReadySubtasks($id);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            $batch = DB::table('team_tasks')->where($owner)->where('message_id', $message)->value('batch_no');
            if (! $batch) {
                throw $e;
            }
        }

        return $this->status($batch, $owner);
    }

    public function cancel(string $batch, array $owner, ContentTasks $tasks): string
    {
        if (preg_match('/^B[A-Z0-9]{26}$/D', $batch)) {
            $ids = DB::table('team_tasks')->where($owner)->where('batch_no', $batch)
                ->whereIn('status', ['running', 'pending'])->orderBy('id')->pluck('id');
            foreach ($ids as $id) {
                $tasks->stop($id);
            }
        }

        return $this->status($batch, $owner);
    }

    public function status(string $batch, array $owner): string
    {
        if (! preg_match('/^B[A-Z0-9]{26}$/D', $batch)) {
            return '请输入回执中的完整批次号。';
        }
        $rows = DB::table('team_tasks')->where($owner)->where('batch_no', $batch)->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return '未找到当前会话中由你发起的批次。';
        }
        $reports = DB::table('team_subtasks')->whereIn('task_id', $rows->pluck('id'))->where('agent', 'health')->pluck('output_json', 'task_id');
        $labels = ['pending' => '排队中', 'running' => '执行中', 'succeeded' => '已完成', 'failed' => '失败', 'cancelled' => '已取消'];
        $counts = [];
        foreach ($rows->countBy('status') as $status => $count) {
            $counts[] = $labels[$status].' '.$count;
        }
        $first = $rows->first();
        $mode = count(json_decode($first->plan_json, true)['steps']) === 1 ? '商品体检' : '批量草稿';
        $lines = ["$mode · $first->store_name · $batch", implode(' / ', $counts)];
        foreach ($rows as $task) {
            $report = json_decode($reports[$task->id] ?? '{}', true);
            $detail = $task->error ?? (isset($report['health']) ? ProductHealth::summary($report['health']) : '');
            $lines[] = trim("$task->sku · {$labels[$task->status]} · $task->task_no ".Str::limit($detail, 180));
        }
        $lines[] = "批次状态 $batch\n取消批次 $batch\n单项详情请发送「任务状态 T开头的任务号」。";

        return implode("\n", $lines);
    }
}
