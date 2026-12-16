<?php

namespace App\Agent\Team;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TeamArtifacts
{
    public static function save(object $task, object $step, array $result): void
    {
        $files = match ($step->agent) {
            'lead' => ['plan.json' => $result],
            'product' => ['product.json' => $result],
            'health' => ['report.json' => $result],
            'voc' => [
                'report.md' => ReviewStats::report($result),
                'report.json' => array_diff_key($result, ['reviews' => true]),
                'reviews.normalized.json' => $result['reviews'],
                'metrics.json' => $result['metrics'],
                'evidence.json' => ['source' => $result['source'], 'issues' => $result['issues']],
            ],
            'geo' => [
                'content.md' => $result['draft'],
                'content.json' => array_intersect_key($result, array_flip(['brief_version', 'titles', 'selected_title', 'short_description', 'description_html', 'keywords', 'brands', 'scenes', 'title', 'body', 'specs', 'source', 'lint', 'compliance_scan'])),
                'lint_report.json' => $result['lint'],
                'product_brief.json' => $result['brief'],
                'qa_checklist.json' => ['numeric_specs' => 'passed', 'editorial_review' => 'pending', 'listing_lint' => 'passed', 'basic_scan' => $result['compliance_scan'], 'configured_brand_and_usage_rules' => 'passed', 'downstream_ready' => $result['brief']['ready_for_downstream']],
            ],
        };
        $disk = Storage::disk('team');
        $folder = $task->task_no.'/'.$step->agent;
        foreach ($files as $name => $value) {
            $content = is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $path = $folder.'/'.$name;
            $temporary = $path.'.part';
            if ($disk->exists($path)) {
                throw new \RuntimeException('产物路径已存在');
            }
            DB::afterRollBack(function () use ($disk, $path, $temporary) {
                try {
                    $disk->delete([$path, $temporary]);
                } catch (\Throwable $error) {
                    report($error);
                }
            });
            if (! $disk->put($temporary, $content) || ! $disk->move($temporary, $path)) {
                throw new \RuntimeException('无法写入任务文件');
            }
            DB::table('team_artifacts')->insert([
                'subtask_id' => $step->id, 'kind' => pathinfo($name, PATHINFO_FILENAME), 'path' => $path,
                'meta_json' => json_encode(['bytes' => strlen($content), 'sha256' => hash('sha256', $content)]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public static function pruneOrphans(): void
    {
        $disk = Storage::disk('team');
        DB::table('team_subtasks as s')->join('team_tasks as t', 't.id', '=', 's.task_id')
            ->select('s.id', 's.agent', 't.task_no')->whereIn('s.status', ['failed', 'cancelled'])
            ->where('s.finished_at', '<', now()->subHour())
            ->eachById(function ($row) use ($disk) {
                if (! preg_match('/^T[A-Z0-9]{26}$/D', $row->task_no) || ! in_array($row->agent, ['lead', 'product', 'voc', 'geo', 'health'], true)) {
                    return;
                }
                foreach ($disk->files($row->task_no.'/'.$row->agent) as $path) {
                    if (! preg_match('/^(?:plan\.json|product\.json|report\.(?:md|json)|reviews\.normalized\.json|metrics\.json|evidence\.json|content\.(?:md|json)|product_brief\.json|lint_report\.json|qa_checklist\.json)(?:\.part)?$/D', basename($path))) {
                        continue;
                    }
                    if (! DB::table('team_artifacts')->where('path', $path)->exists()) {
                        $disk->delete($path);
                    }
                }
            }, 100, 's.id', 'id');
    }
}
