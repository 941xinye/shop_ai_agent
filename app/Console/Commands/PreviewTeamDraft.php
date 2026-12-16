<?php

namespace App\Console\Commands;

use App\Agent\Team\ContentWriter;
use App\Agent\Team\ListingChange;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\OutputInterface;

class PreviewTeamDraft extends Command
{
    protected $signature = 'team:preview {task : 内容矩阵任务号}';

    protected $description = '只读比较 WooCommerce 当前商品与 GEO 草稿，不修改店铺';

    public function handle(ContentWriter $writer, ListingChange $change): int
    {
        $task = DB::table('team_tasks')->where('task_no', $this->argument('task'))->where('status', 'succeeded')->first();
        if (! $task) {
            $this->error('未找到带商品 ID 的已完成草稿，请核对任务号或重新生成。');

            return self::FAILURE;
        }
        try {
            $draft = $change->draft($task);
            $current = $writer->currentProduct($task);
            $change->checkProduct($task, $draft, $current);
        } catch (\DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $changes = [];
        foreach (['name' => 'selected_title', 'short_description_html' => 'short_description', 'description_html' => 'description_html'] as $from => $to) {
            if ($current[$from] !== $draft[$to]) {
                $changes[$from] = ['before' => $current[$from], 'after' => $draft[$to]];
            }
        }
        $this->output->writeln(json_encode([
            'mode' => 'preview_only', 'task' => $task->task_no, 'store' => $task->store_name,
            'sku' => $task->sku, 'product_id' => $current['id'], 'modified_at' => $current['date_modified'],
            'missing_fields' => $draft['brief']['missing_fields'] ?? [], 'changes' => $changes,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
