<?php

use App\Agent\Integrations\FeishuWebSocketHandler;
use App\Agent\Integrations\StoreRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});
function verifyDaily(bool $ok, string $reason): void
{
    if (! $ok) {
        throw new RuntimeException($reason);
    }
}
function dailyPort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) explode(':', stream_socket_get_name($socket, false))[1];
    fclose($socket);

    return $port;
}
$site = app(StoreRegistry::class)->find('p01');
verifyDaily(app()->environment('local') && ($site['environment'] ?? null) === 'test' && ! empty($site['ca_file']), 'Local p01 required');
$fixture = dirname($site['ca_file']);
$nonce = bin2hex(random_bytes(16));
$root = sys_get_temp_dir().'/daily-'.$nonce;
$db = $root.'/test.sqlite';
verifyDaily(mkdir($root, 0700) && touch($db), 'Cannot create sandbox');
$port = dailyPort();
$upstream = dailyPort();
$env = ['DAILY_RUN' => $nonce, 'DAILY_PORT' => (string) $port];
$web = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-S', "127.0.0.1:$upstream", __DIR__.'/woo-daily.php'], $fixture, $env);
$tls = new Process(['node', base_path('scripts/p01-tls.cjs'), (string) $upstream, (string) $port], $fixture);
try {
    $site['url'] = "https://127.0.0.1:$port";
    unset($site['notification_until']);
    $site['notification_chat_id'] = 'oc_offline';
    $site['alert_operators'] = ['ou_fixture', 'ou_peer'];
    $site['alert_supervisors'] = ['ou_lead'];
    $site['webhook_secret'] = bin2hex(random_bytes(32));
    config(['database.default' => 'daily', 'database.connections.daily' => ['driver' => 'sqlite', 'database' => $db],
        'queue.default' => 'database', 'queue.connections.database.connection' => 'daily', 'queue.connections.database.queue' => 'daily', 'queue.failed.database' => 'daily',
        'cache.default' => 'array', 'logging.default' => 'null', 'logging.channels.agent' => config('logging.channels.null'),
        'services.store.sites' => [$site], 'services.store.report_timezone' => 'Asia/Shanghai',
        'services.store.alert_claim_minutes' => 60, 'services.store.alert_work_minutes' => 120,
        'services.store.alerts' => ['sales_drop_percent' => 50, 'refund_percent' => 20, 'zero_days' => 3],
        'services.feishu.base_url' => 'https://cards.test', 'services.feishu.app_id' => 'fake', 'services.feishu.app_secret' => 'fake']);
    verifyDaily(realpath(DB::connection()->getDatabaseName()) === realpath($db), 'DB isolation');
    Http::preventStrayRequests();
    Http::allowStrayRequests([$site['url'].'/wp-json/wc/v3/orders*']);
    $cards = [];
    Http::fake(['cards.test/open-apis/auth/*' => Http::response(['code' => 0, 'tenant_access_token' => 'fake']),
        'cards.test/open-apis/im/*' => function ($request) use (&$cards) {
            $cards[] = json_decode($request['content'], true, flags: JSON_THROW_ON_ERROR);

            return Http::response(['code' => 0, 'data' => ['message_id' => $request['uuid'] ?? 'reply']]);
        }]);
    verifyDaily(Artisan::call('migrate', ['--database' => 'daily', '--force' => true]) === 0, 'Migration');
    $wp = new Process([PHP_BINARY, '-d', 'memory_limit=512M', __DIR__.'/woo-daily.php'], $fixture, $env);
    $wp->setInput($site['webhook_secret'])->setTimeout(120)->mustRun();
    $payload = json_decode($wp->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    verifyDaily(count($payload['events']) === 20, 'Expected 20 WooCommerce callbacks');
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    foreach ($payload['events'] as $i => $event) {
        $day = $payload['days'][$i];
        Carbon::setTestNow(Carbon::parse("2026-12-$day 05:00:00", 'UTC'));
        $headers = ['CONTENT_TYPE' => 'application/json'];
        foreach ($event['headers'] as $key => $value) {
            $headers['HTTP_'.strtoupper(str_replace('-', '_', $key))] = (string) $value;
        }
        foreach ([null, 'duplicate'] as $expected) {
            $request = Request::create('/api/webhook/woocommerce/p01', 'POST', [], [], [], $headers, $event['body']);
            $response = $kernel->handle($request);
            $result = json_decode($response->getContent(), true);
            verifyDaily($response->isOk() && ($expected === 'duplicate' || ($result['processed'] ?? false)) && $result['reason'] === $expected, "Callback $i ".($result['reason'] ?? $response->getStatusCode()));
            $kernel->terminate($request, $response);
        }
    }
    echo "PASS 20 signed callbacks and 20 duplicates\n";
    $web->start();
    $tls->start();
    $tick = $app->make(Schedule::class);
    foreach (['08:59' => 0, '09:00' => 1, '10:00' => 1, '23:00' => 1, '23:01' => 0] as $time => $expected) {
        Carbon::setTestNow(Carbon::parse("2026-12-17 $time", 'Asia/Shanghai')->utc());
        verifyDaily($tick->dueEvents($app)->filter(fn ($job) => str_contains($job->command ?? '', 'store:daily'))->count() === $expected, "Schedule $time");
    }
    Carbon::setTestNow(Carbon::parse('2026-12-17 01:00:00', 'UTC'));
    $work = static function () {
        verifyDaily(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'daily', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1]) === 0, 'Worker');
        verifyDaily(! DB::table('failed_jobs')->exists() && ! DB::table('jobs')->exists(), 'Unfinished jobs');
    };
    verifyDaily(Artisan::call('store:daily') === 0, 'Backlog check');
    verifyDaily(! DB::table('store_notifications')->exists(), 'Backlog not respected');
    $work();
    verifyDaily($tls->isRunning() && $web->isRunning(), 'Loopback services');
    verifyDaily(DB::table('store_webhook_logs')->where('processed', true)->count() === 20, 'Missing callbacks');
    verifyDaily(Artisan::call('store:report-backfill') === 0, 'History replay failed');
    foreach (['02:00', '03:00'] as $utc) {
        Carbon::setTestNow(Carbon::parse("2026-12-17 $utc", 'UTC'));
        verifyDaily(Artisan::call('store:daily') === 0, 'Daily failed');
        $work();
    }
    $reports = DB::table('store_notifications')->where('kind', 'daily')->where('status', 'sent')->orderBy('report_day')->get();
    verifyDaily(DB::table('store_notifications')->where('kind', 'daily')->count() === 7 && $reports->count() === 7, 'Expected seven daily reports');
    foreach ($reports as $i => $report) {
        echo str_replace("\n", ' / ', $report->content).PHP_EOL;
        $expected = $i === 6 ? "平台订单 4 · 疑似漏报 1 [{$payload['missing']}]" : '平台订单 1 · 疑似漏报 0';
        verifyDaily(str_contains($report->content, $expected.' · 币种或金额差异 0 · 仅回调 0'), 'Reconciliation');
        verifyDaily(str_contains($report->content, match ($i) {
            5 => '实收 20.00 · 退款 2.10 · 净额 17.90',
            6 => '实收 20.00 · 退款 23.20 · 净额 -3.20',
            default => '实收 20.00 · 退款 0 · 净额 20.00',
        }), 'Money');
        verifyDaily(collect($cards)->filter(fn ($card) => $card['header']['title']['content'] === '【验收测试】经营日报 · p01' && $card['elements'][0]['text']['content'] === $report->content)->count() === 1, 'Feishu card');
    }
    foreach (['新增订单 3', '付款 1 单 · 退款 2 笔', '订单额 USD 60.00', '订单较前日 +2 · 近7日 9 单', '净额较前日 -21.10 · 近7日净额 114.70'] as $text) {
        verifyDaily(str_contains($reports->last()->content, $text), $text);
    }
    $alerts = collect($cards)->filter(fn ($card) => $card['header']['title']['content'] === '【验收测试】经营异常预警 · p01');
    verifyDaily($alerts->count() === 1 && $alerts->first()['header']['template'] === 'red', 'Expected one combined alert');
    $content = $alerts->first()['elements'][0]['text']['content'];
    verifyDaily(str_contains($content, "疑似漏报 1 单 [{$payload['missing']}]") && str_contains($content, '退款率异常 USD 116.0%'), 'Missing business alert');
    verifyDaily(str_contains($content, "订单 #{$payload['missing']} · 商品 #{$payload['productId']}"), 'Missing order product');
    verifyDaily(str_contains($content, "订单商品 #{$payload['productId']}") && str_contains($content, '退款商品未确认'), 'Unconfirmed refund product');
    verifyDaily(str_contains($content, '承运商') && str_contains($content, '包装') && ! str_contains($content, '13812345678'), 'Reason filtering');
    echo $content.PHP_EOL;
    $cases = DB::table('store_alert_cases')->pluck('id', 'rule');
    verifyDaily($cases->count() === 2 && isset($cases['missing'],$cases['refund:USD']), 'Expected separate alert cases');
    $missingId = 'A'.$cases['missing'];
    $refundId = 'A'.$cases['refund:USD'];
    verifyDaily(str_contains($content, $missingId) && str_contains($content, $refundId), 'Missing case numbers');
    $command = static function (string $text, string $user = 'ou_fixture', ?string $target = null) use (&$cards) {
        $id = bin2hex(random_bytes(8));
        app(FeishuWebSocketHandler::class)->handle([
            'event_type' => 'im.message.receive_v1', 'event_id' => $id,
            'sender' => ['sender_type' => 'user', 'sender_id' => ['open_id' => $user]],
            'message' => ['message_id' => 'om_'.$id, 'message_type' => 'text', 'chat_id' => 'oc_offline', 'mentions' => $target ? [['key' => '@_user_2', 'id' => ['open_id' => $target]]] : [], 'content' => json_encode(['text' => $text.($target ? ' @_user_2' : '')])],
        ]);

        return end($cards)['text'] ?? '';
    };
    verifyDaily(str_contains($command("认领异常 $missingId"), '认领成功'), 'Claim');
    verifyDaily(str_contains($command("认领异常 $missingId", 'ou_peer'), '已由其他人'), 'Conflicting claim');
    verifyDaily(str_contains($command("处理异常 $missingId 已核对投递记录"), '已处理'), 'Resolution');
    verifyDaily(str_contains($command("异常详情 $missingId"), '已核对投递记录'), 'Result');
    $open = $command('未解决异常');
    verifyDaily(str_contains($open, $refundId) && ! str_contains($open, $missingId), 'Open case list');
    echo "PASS two distinct issues, claim conflict, resolution, result and remaining queue\n";
    $advance = static function (int $minutes) use ($work) {
        Carbon::setTestNow(now()->addMinutes($minutes));
        foreach ([1, 2] as $pass) {
            verifyDaily(Artisan::call('store:alert-remind') === 0, 'Reminder scan failed');
            $work();
        }
    };
    // The second daily run already advanced the fixture one hour past creation.
    $advance(0);
    verifyDaily(str_contains(end($cards)['header']['title']['content'], '待认领提醒'), 'Unclaimed reminder');
    verifyDaily(str_contains($command("认领异常 $refundId"), '认领成功'), 'Claim refund');
    verifyDaily(str_contains($command("转派异常 $refundId", 'ou_fixture', 'ou_peer'), '转派成功'), 'Transfer refund');
    $advance(120);
    verifyDaily(str_contains(end($cards)['header']['title']['content'], '处理催办') && str_contains(json_encode(end($cards)), 'ou_peer'), 'New assignee reminder');
    $advance(120);
    verifyDaily(str_contains(end($cards)['header']['title']['content'], '处理超时升级') && str_contains(json_encode(end($cards)), 'ou_lead'), 'Escalation');
    verifyDaily(str_contains($command("处理异常 $refundId 已核实退款", 'ou_peer'), '已处理'), 'Resolve transferred alert');
    $advance(5);
    verifyDaily(DB::table('store_notifications')->whereNotNull('case_id')->where('status', 'sent')->count() === 3, 'Duplicate reminders');
    $stats = $command('异常统计');
    verifyDaily(str_contains($stats, '结案率 100.0%') && str_contains($stats, '转派 1 次') && str_contains($stats, '平均处理 120 分钟'), 'Efficiency');
    echo $stats.PHP_EOL;
    echo "PASS unclaimed, transfer, overdue, escalation and statistics\n";
    echo "PASS one combined missing-order and refund alert\n";
    echo "PASS schedule, backlog, HTTPS reconciliation, trends, seven unique offline cards\n";
} finally {
    $tls->stop();
    $web->stop();
    DB::disconnect('daily');
    (new Filesystem)->deleteDirectory($root);
}
