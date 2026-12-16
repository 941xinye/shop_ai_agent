<?php

namespace App\Listeners;

use App\Services\QueueProcessIdentity;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Singleton]
class QueueHeartbeat
{
    private int $workerTimeout = 60;

    public function __construct(private QueueProcessIdentity $identity) {}

    public function handle(Looping|JobProcessing|JobAttempted|JobTimedOut $event): void
    {
        try {
            if (! $event instanceof Looping) {
                $job = $event->job;
                if (! $job instanceof DatabaseJob) {
                    return;
                }
                $key = ['connection' => $event->connectionName, 'job_id' => $job->getJobId(), 'attempt' => $job->attempts()];
                if ($event instanceof JobProcessing) {
                    $timeout = $job->timeout() ?? $this->workerTimeout;
                    $retry = config("queue.connections.{$event->connectionName}.retry_after");
                    DB::table('queue_worker_leases')->insert($key + [
                        'host' => gethostname(),
                        'pid' => getmypid(),
                        'process_identity' => $this->identity->current(),
                        'seen_at' => now()->timestamp,
                        'deadline' => $job->getJobRecord()->reserved_at + min($retry, $timeout > 0 ? $timeout + 30 : $retry),
                    ]);
                } else {
                    // Worker 的 finally 会触发 JobAttempted，硬超时另走 JobTimedOut。
                    DB::table('queue_worker_leases')->where($key)->delete();
                }

                return;
            }

            $this->workerTimeout = $event->workerOptions?->timeout ?? 60;
            foreach (explode(',', $event->queue) as $queue) {
                $key = "queues:worker:{$event->connectionName}:$queue";
                if (Cache::add("$key:throttle", true, 20)) {
                    Cache::put($key, true, 120);
                }
            }
        } catch (Throwable $e) {
            // 监控存储故障不能阻止任务执行。
            report($e);
        }
    }
}
