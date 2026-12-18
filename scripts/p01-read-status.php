<?php

use App\Agent\Integrations\FeishuClient;
use App\Agent\Integrations\StoreRegistry;
use App\Services\AgentNotificationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$day = $argv[1] ?? '';
$site = app(StoreRegistry::class)->find('p01');
if (! $app->environment('local') || ($site['environment'] ?? null) !== 'test'
    || ! ($route = AgentNotificationService::routeHash($site))
    || rtrim(config('services.feishu.base_url'), '/') !== 'https://open.feishu.cn'
    || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)
    || ! checkdate((int) substr($day, 5, 2), (int) substr($day, 8), (int) substr($day, 0, 4))) {
    fwrite(STDERR, "需要有效的本机 p01 通知窗口、飞书官方地址及报告日期 YYYY-MM-DD。\n");
    exit(1);
}

$rows = DB::table('store_notifications')->where('route_hash', $route)
    ->where('report_day', $day)->whereIn('kind', ['daily', 'business_alert'])
    ->get(['kind', 'status', 'message_id'])->groupBy('kind');
$confirmed = true;
foreach (['daily', 'business_alert'] as $kind) {
    $group = $rows->get($kind, collect());
    $row = $group->first();
    if ($group->count() !== 1 || $row->status !== 'sent' || ! trim((string) $row->message_id)) {
        echo "$kind 缺少唯一成功回执，记录数 ".$group->count().PHP_EOL;
        $confirmed = false;

        continue;
    }

    echo $kind.' '.substr(hash('sha256', $row->message_id), 0, 12).' ';
    try {
        $token ??= app(FeishuClient::class)->getTenantAccessToken();
        $response = Http::withToken($token)->withoutRedirecting()->timeout(8)
            ->get('https://open.feishu.cn/open-apis/im/v1/messages/'.rawurlencode($row->message_id).'/read_users',
                ['user_id_type' => 'open_id', 'page_size' => 10]);
        $code = $response->json('code');
        if ($code === 99991672) {
            echo "飞书拒绝读取已读状态（99991672），需群成员确认。\n";
        } elseif (! $response->successful() || $code !== 0) {
            echo '回读失败，HTTP '.$response->status().'，飞书错误码 '.(int) $code.PHP_EOL;
        } elseif ($response->json('data.items.0.user_id')) {
            echo "至少一名用户已读。\n";

            continue;
        } else {
            echo "暂无已读证据。\n";
        }
    } catch (Throwable $error) {
        echo '回读异常 '.$error::class.PHP_EOL;
    }
    $confirmed = false;
}

exit($confirmed ? 0 : 2);
