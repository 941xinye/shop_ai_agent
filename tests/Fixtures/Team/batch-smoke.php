<?php

use App\Agent\Team\Contracts\ProductBrief;
use App\Agent\Team\ListingReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Loaded by smoke.php after installing isolated storage, workers and HTTP boundaries.
$disk = Storage::disk('team');
$event('health', '商品体检 fixture BATCH-A NO-SPECS');
$command = '批量草稿 fixture BATCH-A，BATCH-B NO-SPECS MISSING BATCH-A';
$event('drafts', $command);
$event('drafts', $command);
$event('cancelled', '批量草稿 fixture BATCH-B');
$cancelled = DB::table('team_tasks')->where('message_id', 'cancelled')->sole();
$event('cancel', '取消批次 '.$cancelled->batch_no);
verifyTeam(DB::table('team_tasks')->count() === 7, 'Duplicate batch');
$run(2);
verifyTeam(DB::table('team_subtasks')->where('task_id', $cancelled->id)->sum('attempts') == 0, 'Cancelled work ran');
$health = DB::table('team_tasks')->where('message_id', 'health')->value('batch_no');
verifyTeam(DB::table('team_tasks')->where('batch_no', $health)->where('status', 'succeeded')->count() === 2, 'Health failed');
$batchNo = DB::table('team_tasks')->where('message_id', 'drafts')->value('batch_no');
$rows = DB::table('team_tasks')->where('batch_no', $batchNo)->get()->keyBy('sku');
verifyTeam($rows->pluck('card_message_id')->filter()->unique()->count() === 4, 'Missing individual cards');
foreach (['MISSING', 'NO-SPECS'] as $sku) {
    verifyTeam($rows[$sku]->status === 'failed' && ! $disk->exists($rows[$sku]->task_no.'/geo/content.json'), 'Invalid draft '.$sku);
}
foreach (['BATCH-A' => '50g', 'BATCH-B' => '70g'] as $sku => $weight) {
    $task = $rows[$sku];
    verifyTeam($task->status === 'succeeded', $sku.' failed '.$task->error);
    $brief = $disk->json($task->task_no.'/geo/product_brief.json');
    ProductBrief::requireReady($brief);
    $draft = $disk->json($task->task_no.'/geo/content.json');
    verifyTeam($brief['review_insights'] === [] && $brief['sku'] === $sku && count($draft['titles']) === 3 && str_contains($draft['description_html'], $weight), 'SKU mismatch');
    echo $sku.' '.$draft['selected_title'].' | '.$draft['body'].PHP_EOL;
}
$event('status', '批次状态 '.$batchNo);
$cards = file($root.'/cards');
$summary = json_decode(json_decode(end($cards), true)[2], true)['text'];
verifyTeam(str_contains($summary, '失败 2') && str_contains($summary, '已完成 2'), 'Incorrect batch status');
verifyTeam(! DB::table('listing_reviews')->exists(), 'Unexpected auto approval');
$reviews = app(ListingReview::class);
$request = ['action' => 'listing_request', 'id' => $rows['BATCH-A']->task_no];
verifyTeam($reviews->action($request, 'tester', 'test-chat', $rows['BATCH-B']->card_message_id)['toast']['type'] === 'error', 'Cross-item approval');
verifyTeam($reviews->action($request, 'tester', 'test-chat', $rows['BATCH-A']->card_message_id)['toast']['type'] === 'success', 'Request blocked');
$run(1);
$review = DB::table('listing_reviews')->sole();
verifyTeam($review->status === 'pending' && $review->task_id === $rows['BATCH-A']->id, 'Review not ready');
verifyTeam($reviews->action(['action' => 'listing_reject', 'id' => $review->id], 'reviewer', 'test-chat', $review->message_id)['toast']['type'] === 'success', 'Rejection failed');
$run(1);
verifyTeam(DB::table('listing_reviews')->sole()->status === 'rejected', 'Rejection not persisted');
echo 'PASS batch '.($live ? 'live model' : 'offline').' health=2 drafts=2 failed=2 cancelled=1 rejected=1'.PHP_EOL;
