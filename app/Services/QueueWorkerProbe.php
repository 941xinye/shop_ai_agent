<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

class QueueWorkerProbe
{
    /** @return array<string, int> 每次领取独立判断，避免旧进程的状态覆盖重领任务。 */
    public function inspect(bool $refresh): array
    {
        $now = now()->timestamp;
        $leases = DB::table('queue_worker_leases')->where('deadline', '>', $now)->get();
        $local = $leases->where('host', gethostname());
        $pids = $local->isEmpty() ? [] : $this->phpProcesses();
        $live = [];
        $dead = [];
        $active = [];
        foreach ($leases as $lease) {
            if ($lease->host === gethostname()) {
                if (! isset($pids[$lease->pid])) {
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

    /** @return array<int, true> */
    private function phpProcesses(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $process = new Process(['tasklist.exe', '/FI', 'IMAGENAME eq php.exe', '/FO', 'CSV', '/NH']);
            $output = $process->setTimeout(5)->mustRun()->getOutput();
            preg_match_all('/^"php\.exe","(\d+)"/mi', $output, $matches);
            $pids = array_fill_keys($matches[1], true);
        } else {
            $process = new Process(['ps', '-eo', 'pid=,stat=,comm=']);
            $output = $process->setTimeout(5)->mustRun()->getOutput();
            preg_match_all('/^\s*(\d+)\s+[^Z\s]\S*\s+php[\d.]*\s*$/mi', $output, $matches);
            $pids = array_fill_keys($matches[1], true);
        }
        if (! isset($pids[getmypid()])) {
            throw new RuntimeException('Cannot inspect PHP worker processes.');
        }

        return $pids;
    }
}
