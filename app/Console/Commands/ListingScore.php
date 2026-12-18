<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class ListingScore extends Command
{
    protected $signature = 'team:listing-score {sample : 本机评测 JSONL 文件名} {--template : 生成同名空白 CSV 评分表}';

    protected $description = '根据运营逐件评分统计商品原样采纳率与修改成本';

    private const HEADER = ['id', 'decision', 'factual_error', 'missing_point', 'minutes'];

    public function handle(): int
    {
        $file = $this->argument('sample');
        $disk = Storage::disk('local');
        if (! preg_match('/^[a-zA-Z0-9_-]+\.jsonl$/D', $file) || ! $disk->exists($file)) {
            return $this->invalid('请提供 storage/app/private 中的 JSONL 文件名');
        }
        $items = [];
        foreach (explode("\n", trim((string) $disk->get($file))) as $line) {
            $row = json_decode($line, true);
            $id = $row['id'] ?? null;
            if (! is_string($id) || ! ctype_digit($id) || isset($items[$id]) || ! in_array($row['status'] ?? null, ['passed', 'failed'], true)) {
                return $this->invalid('样本格式错误或商品 ID 重复');
            }
            $items[$id] = $row['status'];
        }
        $pending = array_filter($items, fn ($status) => $status === 'passed');
        $count = count($pending);
        if (! $count) {
            return $this->invalid('无可供评审的草稿');
        }
        $csv = $disk->path(basename($file, '.jsonl').'.csv');
        if ($this->option('template')) {
            $out = @fopen($csv, 'xb');
            if (! $out) {
                return $this->invalid('评分表已存在或无法创建');
            }
            fputcsv($out, self::HEADER, escape: '');
            foreach (array_keys($pending) as $id) {
                fputcsv($out, [$id, '', '', '', ''], escape: '');
            }
            fclose($out);
            $this->info($csv);

            return self::SUCCESS;
        }

        if (! is_readable($csv)) {
            return $this->invalid('请先用 --template 生成评分表');
        }
        $input = new \SplFileObject($csv);
        $input->setCsvControl(',', '"', '');
        // Strip the Excel BOM before CSV parsing so a quoted first field stays quoted.
        if ($input->fread(3) !== "\xEF\xBB\xBF") {
            $input->rewind();
        }
        $header = $input->fgetcsv();
        if ($header !== self::HEADER) {
            return $this->invalid('请保留原始 CSV 表头');
        }
        $accepted = $errors = $missing = $minutes = 0;
        while (($row = $input->fgetcsv()) !== false) {
            if ($row === [null]) {
                continue;
            }
            if (count($row) !== 5 || ! isset($pending[$row[0]])) {
                return $this->invalid('评分列数错误、商品未知或重复');
            }
            [$id, $decision, $error, $gap, $time] = $row;
            if (! in_array($decision, ['accept', 'edit', 'reject'], true)
                || ! in_array($error, ['0', '1'], true) || ! in_array($gap, ['0', '1'], true)
                || ! is_numeric($time) || ! is_finite((float) $time) || $time < 0
                || ($decision === 'accept' && ($error || $time > 0))) {
                return $this->invalid("商品 $id 评分不完整或有冲突");
            }
            unset($pending[$id]);
            $accepted += (int) ($decision === 'accept');
            $errors += $error;
            $missing += $gap;
            $minutes += $time;
        }
        if ($pending) {
            return $this->invalid('仍有未评分商品');
        }
        $total = count($items);
        $this->line(sprintf('samples=%d failed=%d reviewed=%d accepted=%d adoption=%.2f%% factual_errors=%d missing_points=%d avg_minutes=%.2f',
            $total, $total - $count, $count, $accepted, 100 * $accepted / $total, $errors, $missing, $minutes / $count));

        return self::SUCCESS;
    }

    private function invalid(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
