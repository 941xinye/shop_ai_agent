<?php

namespace App\Console\Commands;

use App\Agent\Team\AdMetrics;
use DomainException;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class TeamAds extends Command
{
    protected $signature = 'team:ads {csv : UTF-8 CSV，每行一个独立点击归因样本}';

    protected $description = '只读诊断广告。表头 sku,impressions,clicks,orders,spend,revenue,margin_pct，利润率填扣除非广告成本后的百分数';

    public function handle(AdMetrics $metrics): int
    {
        $path = realpath($this->argument('csv'));
        if (! $path || ! is_file($path) || filesize($path) > 5000000 || ! ($stream = @fopen($path, 'rb'))) {
            $this->error('请选择 5 MB 以内的本地报表。');

            return self::FAILURE;
        }
        $results = [];
        $line = 1;
        try {
            $header = fgetcsv($stream, escape: '') ?: [];
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0] ?? '');
            if ($header !== AdMetrics::HEADER) {
                throw new DomainException('需要表头 '.implode(',', AdMetrics::HEADER));
            }
            while (($row = fgetcsv($stream, escape: '')) !== false) {
                $line++;
                if ($line > 10001) {
                    throw new DomainException('每次最多处理一万条');
                }
                $results[] = $metrics->diagnose($row);
            }
            if (! $results) {
                throw new DomainException('缺少数据');
            }
        } catch (DomainException $e) {
            $this->error("记录 $line ".$e->getMessage());

            return self::FAILURE;
        } finally {
            fclose($stream);
        }
        $this->output->writeln(json_encode($results, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
