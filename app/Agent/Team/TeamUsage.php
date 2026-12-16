<?php

namespace App\Agent\Team;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;

final class TeamUsage
{
    public static function start(string $model): ?int
    {
        $step = Context::getHidden('team_subtask_id');
        if (! $step) {
            return null;
        }

        return DB::table('team_model_calls')->insertGetId(['subtask_id' => $step, 'model' => $model, 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function finish(int $id, string $model, array $usage): void
    {
        $tokens = static fn ($value) => is_int($value) && $value >= 0 ? $value : null;
        $input = $tokens($usage['prompt_tokens'] ?? null);
        $output = $tokens($usage['completion_tokens'] ?? null);
        if ($input === null && $output === null) {
            return;
        }
        $rates = config('team.model_rates', [])[$model] ?? [];
        $price = null;
        $valid = static fn ($value) => (is_string($value) || is_int($value)) && preg_match('/^\d{1,9}(?:\.\d{1,9})?$/D', (string) $value);
        if ($input !== null && $output !== null && $valid($rates['input'] ?? null) && $valid($rates['output'] ?? null)) {
            $price = (string) BigDecimal::of($rates['input'])->multipliedBy($input)
                ->plus(BigDecimal::of($rates['output'])->multipliedBy($output))->withPointMovedLeft(6);
        }
        DB::table('team_model_calls')->where('id', $id)->update(['input_tokens' => $input, 'output_tokens' => $output, 'estimated_usd' => $price, 'updated_at' => now()]);
    }

    public static function summary(array $steps): string
    {
        $calls = DB::table('team_model_calls')->whereIn('subtask_id', $steps)->orderBy('id')->get();
        if ($calls->isEmpty()) {
            return '暂无模型调用记录';
        }
        $lines = ['模型调用 '.$calls->count().' 次'];
        foreach ($calls->groupBy('model') as $model => $group) {
            $partial = $group->containsStrict('input_tokens', null) || $group->containsStrict('output_tokens', null);
            $known = static fn ($field) => $group->whereNotNull($field)->isEmpty() ? '未知' : $group->sum($field);
            $tokens = ($partial ? '用量不完整，仅列已知值 · ' : '').'输入 '.$known('input_tokens').' · 输出 '.$known('output_tokens');
            $lines[] = "$model × {$group->count()} · $tokens";
        }
        if ($calls->containsStrict('estimated_usd', null)) {
            $lines[] = '费用未知，缺少用量或单价';
        } else {
            $lines[] = '预估 USD '.BigDecimal::sum(...$calls->pluck('estimated_usd')->all());
        }

        return implode("\n", $lines);
    }
}
