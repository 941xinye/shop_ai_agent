<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class QueueWorkerProbe
{
    public function __construct(private QueueProcessIdentity $identity) {}

    /** @return array<string, int> 每次领取独立判断，避免旧进程的状态覆盖重领任务。 */
    public function inspect(bool $refresh): array
    {
        $now = now()->timestamp;
        $leases = DB::table('queue_worker_leases')->where('deadline', '>', $now)->get();
        $local = $leases->where('host', gethostname());
        $pids = $local->isEmpty() ? [] : $this->identity->read($local->pluck('pid')->unique()->all());
        $live = [];
        $dead = [];
        $active = [];
        foreach ($leases as $lease) {
            if ($lease->host === gethostname()) {
                if (! isset($pids[$lease->pid]) || $lease->process_identity !== $pids[$lease->pid]) {
                    $dead[] = $lease->id;

                    continue;
                }
                $live[] = $lease->id;
            } elseif ($lease->seen_at <= $now - 120) {
                continue;
            }
            $active["$lease->connection:$lease->job_id:$lease->attempt"] = $lease->deadline;
        }

        if ($refresh) {
            DB::table('queue_worker_leases')->whereIn('id', $live)->update(['seen_at' => $now]);
            DB::table('queue_worker_leases')->whereIn('id', $dead)->orWhere('deadline', '<=', $now)->delete();
        }

        return $active;
    }
}
