<?php

namespace App\Agent\Team;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TeamTaskBus
{
    // Creation and completion hold the parent task lock while writing the graph.
    public static function install(int $id, array $plan): void
    {
        DB::table('team_tasks')->where('id', $id)->update(['plan_json' => json_encode($plan, JSON_THROW_ON_ERROR)]);
        foreach ($plan['steps'] as $step) {
            DB::table('team_subtasks')->insert([
                'task_id' => $id, 'step_no' => $step['step_no'], 'agent' => $step['agent'],
                'depends_on' => json_encode($step['depends_on'], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public static function ready(object $step, Collection $steps): bool
    {
        if ($step->status !== 'pending') {
            return false;
        }
        foreach (json_decode($step->depends_on, true, 512, JSON_THROW_ON_ERROR) as $number) {
            if ($steps->get($number)?->status !== 'succeeded') {
                return false;
            }
        }

        return true;
    }

    public static function dispatchReadySubtasks(int $id, bool $recover = false): void
    {
        $steps = DB::table('team_subtasks')->where('task_id', $id)->get()->keyBy('step_no');
        foreach ($steps as $step) {
            if (! self::ready($step, $steps)) {
                continue;
            }
            if ($step->dispatched_at !== null && (! $recover || $step->dispatched_at > now()->subMinutes(5)->toDateTimeString())) {
                continue;
            }
            ContentDelivery::queueStep($id, $step->agent);
        }
    }

    public static function recover(int $id): void
    {
        DB::transaction(function () use ($id) {
            $task = DB::table('team_tasks')->lockForUpdate()->find($id);
            if ($task && in_array($task->status, ['pending', 'running'], true)) {
                self::dispatchReadySubtasks($id, true);
            }
        });
    }
}
