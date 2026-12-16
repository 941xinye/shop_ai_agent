<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Run through smoke.php --center. Only the model endpoint may be live.
$ask = static function (string $id, string $text, string $user = 'tester', string $chat = 'test-chat') use ($root, $event): string {
    $event($id, $text, $user, $chat);
    $records = file($root.'/cards');
    [, $url,$content] = json_decode(end($records), true, flags: JSON_THROW_ON_ERROR);
    verifyTeam(str_ends_with($url, "/$id/reply"), "No reply for $id");

    return json_decode($content, true, flags: JSON_THROW_ON_ERROR)['text'];
};
$event('health', '商品体检 fixture BATCH-A BATCH-B NO-SPECS MISSING');
$event('draft', '批量草稿 fixture BATCH-A NO-SPECS');
$tasks = DB::table('team_tasks')->orderBy('id')->get();
verifyTeam($tasks->count() === 6, 'Task count');
$parent = $tasks[4];
verifyTeam(str_contains($ask('first', '任务中心'), '下一页') && str_contains($ask('second', '任务中心 2'), $tasks[0]->task_no), 'Pagination');
verifyTeam(str_contains($ask('pending', '任务详情 '.$parent->task_no), '0/2'), 'Progress');
$event('cancel', '取消任务 '.$parent->task_no);
$run(2);
verifyTeam(str_contains($ask('failed', '任务中心 失败'), $tasks[5]->task_no), 'Failed filter');
verifyTeam(str_contains($ask('why', '任务详情 '.$tasks[5]->task_no), 'INPUT_MISSING'), 'Missing failure reason');
verifyTeam(str_contains($ask('cancelled', '任务中心 已取消'), $parent->task_no), 'Cancelled filter');
verifyTeam(DB::table('team_model_calls')->count() === 0, 'Unexpected model call');
foreach ([['other', 'test-chat'], ['tester', 'other']] as $i => [$user,$chat]) {
    foreach (['任务详情', '重试任务'] as $verb) {
        verifyTeam(str_contains($ask("denied-$i-".md5($verb), "$verb $parent->task_no", $user, $chat), '未找到'), 'Scope leaked');
    }
}
$retry = '重试任务 '.$parent->task_no;
$receipt = $ask('retry', $retry);
$event('retry', $retry);
verifyTeam($receipt === $ask('again', $retry), 'Duplicate retry');
$child = DB::table('team_tasks')->where('retry_of', $parent->task_no)->sole();
verifyTeam(DB::table('team_tasks')->count() === 7 && $parent->batch_no !== $child->batch_no && $child->sku === $parent->sku, 'Retry scope');
$run(2);
$detail = $ask('result', '任务详情 '.$child->task_no);
foreach (['已完成步骤 2/2', 'health/report.json', 'geo/content.md', $parent->task_no, '模型调用'] as $part) {
    verifyTeam(str_contains($detail, $part), "Missing $part");
}
verifyTeam(str_contains($ask('original', '任务详情 '.$parent->task_no), '重试记录 '.$child->task_no), 'Missing retry link');
verifyTeam(DB::table('team_tasks')->find($parent->id)->status === 'cancelled' && ! DB::table('listing_reviews')->exists(), 'Parent or approval changed');
$ids = DB::table('team_subtasks')->where('task_id', $child->id)->pluck('id');
$files = DB::table('team_artifacts')->whereIn('subtask_id', $ids)->get();
verifyTeam($files->count() === 6, 'Artifact count');
foreach ($files as $file) {
    $meta = json_decode($file->meta_json, true);
    $body = Storage::disk('team')->get($file->path);
    verifyTeam(hash('sha256', $body) === $meta['sha256'] && strlen($body) === $meta['bytes'], 'Artifact mismatch');
}
$calls = DB::table('team_model_calls')->whereIn('subtask_id', $ids)->get();
verifyTeam($calls->count() >= 1 && $calls->count() === DB::table('team_model_calls')->count(), 'Call attribution');
if (! $live) {
    verifyTeam(str_contains($detail, 'USD 0.000300'), 'Offline cost mismatch');
}
echo 'PASS center '.($live ? 'live' : 'offline').' tasks=7 denied=4 retries=1 artifacts=6 calls='.$calls->count().' input='.$calls->sum('input_tokens').' output='.$calls->sum('output_tokens').' incomplete='.$calls->whereNull('input_tokens')->count().PHP_EOL;
