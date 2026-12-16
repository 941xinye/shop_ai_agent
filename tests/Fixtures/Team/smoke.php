<?php

use App\Agent\Integrations\FeishuWebSocketHandler;
use App\Agent\Team\Contracts\ProductBrief;
use App\Agent\Team\TeamLeadAgent;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Team\Listing;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function verifyTeam(bool $ok, string $reason): void
{
    if (! $ok) {
        throw new RuntimeException($reason);
    }
}

$worker = ($argv[1] ?? '') === 'worker';
$live = in_array('--live-model', $argv, true);
$nonce = $worker ? $argv[2] : bin2hex(random_bytes(16));
verifyTeam((bool) preg_match('/^[a-f0-9]{32}$/D', $nonce), 'Invalid run');
$root = sys_get_temp_dir().'/team-smoke-'.$nonce;
$db = $root.'/test.sqlite';
if (! $worker) {
    verifyTeam(mkdir($root, 0700) && touch($db), 'Cannot create temporary database');
    register_shutdown_function(function () use ($root) {
        DB::disconnect('smoke');
        (new Filesystem)->deleteDirectory($root);
    });
}
config([
    'database.default' => 'smoke',
    'database.connections.smoke' => ['driver' => 'sqlite', 'database' => $db, 'busy_timeout' => 15000, 'journal_mode' => 'WAL', 'transaction_mode' => 'IMMEDIATE'],
    'queue.default' => 'database', 'queue.connections.database.connection' => 'smoke', 'queue.failed.database' => 'smoke',
    'cache.default' => 'file', 'cache.stores.file.path' => $root.'/cache', 'cache.stores.file.lock_path' => $root.'/locks',
    'filesystems.disks.team.root' => $root.'/files',
    'team.queue' => 'team', 'team.cards' => true, 'team.planning' => true,
    'logging.default' => 'null', 'logging.channels.agent' => config('logging.channels.null'),
    'services.feishu.base_url' => 'https://cards.test', 'services.feishu.app_id' => 'test', 'services.feishu.app_secret' => 'test',
    'services.store.sites' => [['name' => 'fixture', 'driver' => 'woocommerce', 'url' => 'https://shop.test', 'target_market' => 'UK', 'usage_scope_by_sku' => ['TEST' => ['daily wear']]]],
]);
verifyTeam(realpath(DB::connection()->getDatabaseName()) === realpath($db) && is_file($db), 'Isolation failed');
Http::preventStrayRequests();
Http::fake([
    'cards.test/open-apis/auth/*' => Http::response(['code' => 0, 'tenant_access_token' => 'fixture']),
    'cards.test/open-apis/im/*' => function ($r) use ($root) {
        file_put_contents($root.'/cards', json_encode([$r->method(), $r->url(), $r['content']]).PHP_EOL, FILE_APPEND | LOCK_EX);

        return Http::response(['code' => 0, 'data' => ['message_id' => 'test-card']]);
    },
    'shop.test/*' => Http::response([['id' => 1, 'name' => 'Moonlit Watch', 'sku' => 'TEST', 'attributes' => array_map(fn ($name, $value) => ['name' => $name, 'options' => [$value]], ['Weight', 'Case', 'Band', 'Color'], ['50g', 'Steel', 'Cotton', 'Green'])]]),
]);
if ($live) {
    $url = rtrim(config('agent.base_url'), '/').'/chat/completions';
    verifyTeam(str_starts_with($url, 'https://') && ! str_contains($url, '*'), 'HTTPS model required');
    Http::allowStrayRequests([$url]);
} else {
    config(['agent.base_url' => 'https://model.test', 'agent.api_key' => 'fixture']);
    foreach (['lead', 'voc', 'geo'] as $role) {
        config(["team.agents.$role.model" => $role]);
    }
    Http::fake(['model.test/*' => function ($r) {
        $answer = match ($r['model']) {
            'lead' => ['steps' => TeamLeadAgent::PARALLEL],
            'voc' => ['issues' => [['pain' => 'fit', 'quote' => 'scratched my wrist'], ['pain' => 'instructions', 'quote' => 'instructions were unclear'], ['pain' => 'weight', 'quote' => 'too heavy']]],
            'geo' => Listing::draft('Moonlit Watch Guide', 'Weight: 50g'),
        };

        return Http::response(['choices' => [['message' => ['content' => json_encode($answer)]]]]);
    }]);
}
if ($worker) {
    exit(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'team', '--stop-when-empty' => true, '--sleep' => 1, '--max-time' => 240]));
}
verifyTeam(Artisan::call('migrate', ['--force' => true]) === 0, 'Migration failed');
$event = function (string $id, string $text) {
    app(FeishuWebSocketHandler::class)->handle(['event_id' => $id, 'event_type' => 'im.message.receive_v1', 'sender' => ['sender_id' => ['open_id' => 'tester']],
        'message' => ['chat_id' => 'test-chat', 'message_type' => 'text', 'message_id' => $id, 'content' => json_encode(['text' => $text])]]);
};
$run = function (int $count) use ($nonce, $live) {
    $workers = [];
    try {
        for ($i = 0; $i < $count; $i++) {
            $p = new Process([PHP_BINARY, __FILE__, 'worker', $nonce, ...($live ? ['--live-model'] : [])]);
            $p->setTimeout(260)->start();
            $workers[] = $p;
        }
        foreach ($workers as $p) {
            verifyTeam($p->wait() === 0, 'Worker error: '.$p->getErrorOutput().$p->getOutput());
        }
    } finally {
        foreach ($workers as $p) {
            $p->stop();
        }
    }
    verifyTeam(! DB::table('failed_jobs')->exists() && ! DB::table('jobs')->exists(), 'Undelivered jobs');
};
$command = "内容矩阵 fixture TEST\n2/5 The strap scratched my wrist.\n1/5 The instructions were unclear.\n3/5 The watch was too heavy.\n2/5 The box arrived damaged.";
$event('start', $command);
$event('start', $command);
verifyTeam(DB::table('team_tasks')->count() === 1 && DB::table('jobs')->count() === 2, 'Duplicate event');
// Simulate losing the lead job before any worker claims it.
verifyTeam(DB::table('jobs')->where('payload', 'like', '%RunContentStep%')->delete() === 1, 'No lead job');
DB::table('team_subtasks')->update(['dispatched_at' => now()->subMinutes(6)]);
Artisan::call('team:recover');
verifyTeam(DB::table('jobs')->count() === 2, 'Recovery failed');
$run(2);
$task = DB::table('team_tasks')->sole();
verifyTeam($task->status === 'succeeded' && ! DB::table('team_subtasks')->where('attempts', '!=', 1)->exists(), 'Task status '.$task->status);
$files = DB::table('team_artifacts')->get();
verifyTeam($files->count() === (DB::table('team_subtasks')->where('agent', 'product')->exists() ? 12 : 11), 'Missing artifacts');
$disk = Storage::disk('team');
foreach ($files as $file) {
    verifyTeam(hash('sha256', $disk->get($file->path)) === json_decode($file->meta_json, true)['sha256'], 'Hash mismatch');
}
ProductBrief::requireReady($disk->json($task->task_no.'/geo/product_brief.json'));
$content = $disk->json($task->task_no.'/geo/content.json');
verifyTeam(count($content['titles']) === 3 && str_contains($content['description_html'], '<table>'), 'Incomplete draft');
$event('query', '任务状态 '.$task->task_no);
$run(1);
$cards = array_map(fn ($line) => json_decode($line, true), file($root.'/cards'));
$query = array_pop($cards);
verifyTeam(str_ends_with($cards[0][1], '/start/reply') && str_ends_with($query[1], '/query/reply'), 'Unexpected reply');
$last = end($cards);
verifyTeam($last[0] === 'PATCH' && str_ends_with($last[1], '/test-card') && str_contains($last[2], '待人工审核') && $query[2] === $last[2], 'Card mismatch');
$event('second', $command);
$second = DB::table('team_tasks')->where('message_id', 'second')->sole();
$event('cancel', '取消任务 '.$second->task_no);
$run(1);
verifyTeam(DB::table('team_tasks')->find($second->id)->status === 'cancelled'
    && DB::table('team_subtasks')->where('task_id', $second->id)->sum('attempts') == 0
    && DB::table('team_artifacts')->count() === $files->count(), 'Cancelled work ran');
echo 'PASS '.($live ? 'live model' : 'offline').' artifacts='.$files->count().' first_task_cards='.(count($cards) + 1).' cancelled=1'.PHP_EOL;
