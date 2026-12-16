<?php

use GuzzleHttp\Client;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

function checkNotice(bool $ok, string $reason): void
{
    if (! $ok) {
        throw new RuntimeException($reason);
    }
}

$server = PHP_SAPI === 'cli-server';
$site = '【验收测试】P1-2';
$path = '/api/webhook/woocommerce/'.rawurlencode($site);
if ($server) {
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || $_SERVER['REQUEST_URI'] !== $path || $_SERVER['REQUEST_METHOD'] !== 'POST' || ! getenv('NOTICE_RUN')) {
        http_response_code(404);
        exit;
    }
} elseif (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $server) {
    set_exception_handler(static function (Throwable $error): never {
        fwrite(STDERR, $error->getMessage().PHP_EOL);
        exit(1);
    });
}
$live = ! $server && in_array('--live-feishu', $argv, true);
$chat = $server ? getenv('NOTICE_TARGET') : ($live ? getenv('NOTICE_TEST_CHAT_ID') : 'oc_offline');
checkNotice((bool) preg_match('/^oc_[a-zA-Z0-9_-]+$/D', (string) $chat), 'Missing NOTICE_TEST_CHAT_ID');
$nonce = $server ? getenv('NOTICE_RUN') : bin2hex(random_bytes(16));
$secret = $server ? getenv('NOTICE_SECRET') : bin2hex(random_bytes(32));
checkNotice((bool) preg_match('/^[a-f0-9]{32}$/D', $nonce), 'Invalid run');
$root = sys_get_temp_dir().'/team-smoke-'.$nonce;
$db = $root.'/test.sqlite';
if (! $server) {
    checkNotice(mkdir($root, 0700) && touch($db), 'Temporary database failed');
    register_shutdown_function(static function () use ($root) {
        DB::disconnect('notice');
        (new Filesystem)->deleteDirectory($root);
    });
}
checkNotice(is_file($db), 'Missing SQLite sandbox');
config([
    'database.default' => 'notice', 'database.connections.notice' => ['driver' => 'sqlite', 'database' => $db, 'busy_timeout' => 15000],
    'queue.default' => 'database', 'queue.connections.database.connection' => 'notice', 'queue.connections.database.queue' => 'notice', 'queue.failed.database' => 'notice',
    'cache.default' => 'array', 'logging.default' => 'null', 'logging.channels.agent' => config('logging.channels.null'),
    'services.store.sites' => [['name' => $site, 'driver' => 'woocommerce', 'url' => 'http://127.0.0.1:19876', 'webhook_secret' => $secret, 'notification_chat_id' => $chat]],
    'services.store.report_timezone' => 'Asia/Shanghai', 'services.store.low_stock_threshold' => 5,
]);
checkNotice(realpath(DB::connection()->getDatabaseName()) === realpath($db), 'DB isolation failed');
Http::preventStrayRequests();
if ($server) {
    $app->handleRequest(Request::capture());
    exit;
}

checkNotice(Artisan::call('migrate', ['--database' => 'notice', '--force' => true]) === 0, 'Migration failed');
$fixture = getenv('LISTING_WP_FIXTURE');
checkNotice($fixture && is_dir($fixture), 'Set LISTING_WP_FIXTURE');
$wp = new Process([PHP_BINARY, '-d', 'memory_limit=512M', __DIR__.'/woo-review.php', 'notifications', $nonce], $fixture);
$wp->setInput($secret)->setTimeout(90)->mustRun();
$payload = json_decode($wp->getOutput(), true, flags: JSON_THROW_ON_ERROR);
checkNotice($payload['source'] === 'http://127.0.0.1:19876/' && count($payload['events']) === 3, 'Unexpected WooCommerce source');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$listener = new Process([PHP_BINARY, '-S', $address, '-t', $root, __FILE__], base_path(), [
    'NOTICE_RUN' => $nonce, 'NOTICE_SECRET' => $secret, 'NOTICE_TARGET' => $chat,
]);
$listener->setTimeout(120)->start();
try {
    for ($i = 0; $i < 100; $i++) {
        $ready = @stream_socket_client('tcp://'.$address, $errno, $errstr, 0.1);
        if ($ready) {
            fclose($ready);
            break;
        }
        usleep(50000);
    }
    checkNotice($listener->isRunning() && $ready !== false, 'Loopback HTTP server failed');
    $post = static function ($event) use ($address, $path) {
        $client = new Client(['proxy' => '', 'allow_redirects' => false, 'timeout' => 25, 'http_errors' => false]);
        $response = $client->post('http://'.$address.$path, ['body' => $event['body'], 'headers' => array_map('strval', $event['headers'])]);
        checkNotice($response->getStatusCode() === 200, 'Callback HTTP '.$response->getStatusCode());

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    };
    $invalid = $payload['events'][0];
    $invalid['body'] .= ' ';
    checkNotice($post($invalid)['reason'] === 'verify_failed', 'Tampered payload accepted');
    foreach ($payload['events'] as $event) {
        $result = $post($event);
        checkNotice($result['processed'] && $result['reason'] === null, 'Unexpected webhook result '.($result['reason'] ?? ''));
        checkNotice($post($event)['reason'] === 'duplicate', 'Duplicate not detected');
    }
} finally {
    $listener->stop();
}
checkNotice(DB::table('store_webhook_logs')->count() === 3 && DB::table('jobs')->count() === 3, 'Event count mismatch');
echo "PASS loopback · 3 accepted, 3 duplicates, 1 invalid signature rejected\n";
$work = static function (int $max) {
    checkNotice(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'notice', '--stop-when-empty' => true, '--sleep' => 0, '--max-jobs' => $max, '--tries' => 1]) === 0, 'Worker failed');
    checkNotice(! DB::table('failed_jobs')->exists(), 'Failed queue jobs');
};
$work(3);
// Advance only this isolated process to the next reporting day.
Carbon::setTestNow(now()->addDay());
foreach ([1, 2] as $pass) {
    checkNotice(Artisan::call('store:daily') === 0, 'Report generation failed');
}
$rows = DB::table('store_notifications')->orderBy('id')->get();
checkNotice($rows->pluck('kind')->all() === ['order', 'stock', 'exception', 'daily'] && DB::table('jobs')->count() === 4, 'Unexpected outbound jobs');
$expected = ['order' => 'USD 20.00', 'stock' => '库存 3', 'exception' => '支付失败', 'daily' => '新增订单 1 · 低库存 1 · 异常 1'];
foreach ($rows as $row) {
    checkNotice($row->status === 'pending' && str_contains($row->content, $expected[$row->kind]) && ! str_contains($row->content, '@'), 'Content mismatch '.$row->kind);
    echo $row->kind.' '.str_replace("\n", ' / ', $row->content).PHP_EOL;
}
checkNotice(str_contains($rows->last()->content, 'USD 20.00'), 'Daily amount mismatch');
if ($live) {
    checkNotice(config('services.feishu.base_url') === 'https://open.feishu.cn', 'Unexpected Feishu base URL');
    Http::allowStrayRequests(['https://open.feishu.cn/open-apis/auth/v3/tenant_access_token/internal',
        'https://open.feishu.cn/open-apis/im/v1/messages?receive_id_type=chat_id']);
} else {
    config(['services.feishu.base_url' => 'https://cards.test', 'services.feishu.app_id' => 'fixture', 'services.feishu.app_secret' => 'fixture']);
    Http::fake(['cards.test/open-apis/auth/*' => Http::response(['code' => 0, 'tenant_access_token' => 'fixture']),
        'cards.test/open-apis/im/*' => fn ($request) => Http::response(['code' => 0, 'data' => ['message_id' => $request['uuid']]])]);
}
$work(4);
$sent = DB::table('store_notifications')->orderBy('id')->get();
foreach ($sent as $row) {
    echo $row->kind.' '.$row->status.' attempts='.$row->attempts.' '.($row->last_error ?? substr(hash('sha256', (string) $row->message_id), 0, 10)).PHP_EOL;
}
checkNotice($sent->where('status', 'sent')->count() === 4 && $sent->pluck('message_id')->filter()->unique()->count() === 4 && ! DB::table('jobs')->exists(), 'Delivery incomplete');
echo 'PASS '.($live ? 'live Feishu' : 'offline').' 4 unique messages'.PHP_EOL;
