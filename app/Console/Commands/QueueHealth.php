<?php

namespace App\Console\Commands;

use App\Services\QueueAlerts;
use App\Services\QueueWorkerProbe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class QueueHealth extends Command
{
    protected $signature = 'ops:queue-health {--monitor : Record scheduler heartbeat and emit alerts}
        {--notify : External check with alerts, without refreshing the scheduler heartbeat}
        {--delivery : Read Feishu delivery state only, without sending or querying the queue}
        {--pulse : Refresh local worker leases on a remote worker host}';

    protected $description = '检查数据库队列消费者、积压、超时及调度器状态';

    private array $metrics = [];

    public function handle(QueueWorkerProbe $probe, QueueAlerts $alerts): int
    {
        if (count(array_filter([$this->option('monitor'), $this->option('pulse'), $this->option('notify'), $this->option('delivery')])) > 1) {
            $this->error('请仅选择一种巡检模式。');

            return self::INVALID;
        }
        if ($this->option('delivery')) {
            return $this->checkDelivery($alerts, true);
        }
        $this->metrics = [];
        $default = config('queue.default');
        $queues = [
            [$default, config("queue.connections.$default.queue"), 180],
            [$default, config('team.queue'), 180],
            ['environment', 'environment-setup', 7200],
            ['site_clone', 'site-clone', 3600],
        ];
        $issues = [];
        $now = now()->timestamp;
        $failed = false;

        try {
            $active = $probe->inspect($this->option('monitor') || $this->option('pulse'));
            if ($this->option('pulse')) {
                return self::SUCCESS;
            }
            if ($this->option('monitor')) {
                if (! Cache::put('queues:scheduler', true, 180)) {
                    throw new \RuntimeException('Cannot record scheduler heartbeat.');
                }
            }
            if (! Cache::has('queues:scheduler')) {
                $issues[] = 'scheduler_missing';
            }
            if (count(array_unique(array_column($queues, 1))) !== count($queues)) {
                $issues[] = 'queue_name_collision';
            }

            foreach ($queues as [$connection, $queue, $timeout]) {
                $config = config("queue.connections.$connection");
                if (($config['driver'] ?? null) !== 'database' || ! $queue) {
                    $issues[] = "$connection:unsupported_configuration";

                    continue;
                }
                if ($config['retry_after'] <= $timeout) {
                    $issues[] = "$queue:unsafe_retry_after";
                }
                $jobs = DB::connection($config['connection'])->table($config['table'])->where('queue', $queue);
                $waiting = (clone $jobs)->whereNull('reserved_at')->where('available_at', '<=', $now)
                    ->selectRaw('COUNT(*) as total, MIN(available_at) as oldest')->first();
                $age = $waiting->total ? $now - $waiting->oldest : 0;
                $busy = $stale = 0;
                foreach ($jobs->whereNotNull('reserved_at')->select('id', 'reserved_at', 'attempts')->lazyById() as $job) {
                    // 领取与 JobProcessing 之间存在短暂间隔。
                    if ($job->reserved_at + 10 > $now || isset($active["$connection:$job->id:$job->attempts"])) {
                        $busy++;
                    } else {
                        $stale++;
                    }
                }

                if (! $busy && ! Cache::has("queues:worker:$connection:$queue")) {
                    $issues[] = "$queue:worker_missing";
                }
                if ($stale) {
                    $issues[] = "$queue:reservation_timeout";
                }
                if ($waiting->total >= config('queue.health.limit') || $age >= config('queue.health.wait')) {
                    $issues[] = "$queue:backlog";
                }
                $this->metrics[$queue] = "ready=$waiting->total oldest={$age}s busy=$busy stale=$stale";
                $this->line("$connection/$queue ".$this->metrics[$queue]);
            }
        } catch (Throwable $e) {
            $failed = true;
            $issues[] = 'probe_failed:'.get_class($e);
        }

        foreach ($issues as $issue) {
            $this->error($issue);
        }
        if ($this->option('monitor') || $this->option('notify')) {
            if (! $alerts->report($issues, $this->metrics)) {
                return self::FAILURE;
            }
            $delivery = $this->checkDelivery($alerts);
            if ($failed || $delivery !== self::SUCCESS) {
                return self::FAILURE;
            }
            if ($this->option('monitor')) {
                return self::SUCCESS;
            }
        }

        return $issues ? self::FAILURE : $this->checkDelivery($alerts);
    }

    private function checkDelivery(QueueAlerts $alerts, bool $standalone = false): int
    {
        try {
            $status = $alerts->deliveryStatus();
        } catch (Throwable) {
            $status = ['status' => 'store_unavailable'];
        }
        if ($standalone || ! in_array($status['status'], ['disabled', 'idle', 'confirmed'], true)) {
            $this->line(json_encode(['feishu_delivery' => $status], JSON_THROW_ON_ERROR));
        }
        $healthy = match ($status['status']) {
            'disabled' => ! $standalone,
            'pending' => $this->option('monitor'),
            'idle', 'confirmed' => true,
            default => false,
        };

        return $healthy ? self::SUCCESS : self::FAILURE;
    }
}
