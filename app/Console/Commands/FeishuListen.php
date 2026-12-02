<?php

namespace App\Console\Commands;

use App\Agent\Integrations\FeishuWebSocketResponder;
use App\Agent\Integrations\FeishuWebSocketSupervisor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Throwable;

#[Signature('feishu:listen')]
#[Description('通过官方 Node SDK 接收飞书长连接事件')]
class FeishuListen extends Command
{
    public function handle(FeishuWebSocketResponder $responder): int
    {
        if (config('services.feishu.event_mode') !== 'websocket') {
            $this->error('仅 FEISHU_EVENT_MODE=websocket 时可启动飞书长连接监听。');

            return self::FAILURE;
        }

        $appId = (string) config('services.feishu.app_id', '');
        $appSecret = (string) config('services.feishu.app_secret', '');

        if ($appId === '' || $appSecret === '') {
            $this->error('启动飞书长连接前，请配置 FEISHU_APP_ID 和 FEISHU_APP_SECRET。');

            return self::FAILURE;
        }

        $sidecarInput = new InputStream;
        $workerInput = new InputStream;
        $sidecar = new Process(
            [(string) config('services.feishu.ws_node_binary', 'node'), base_path('resources/js/feishu-websocket.mjs')],
            base_path(),
            [
                'FEISHU_APP_ID' => $appId,
                'FEISHU_APP_SECRET' => $appSecret,
                'FEISHU_BASE_URL' => (string) config('services.feishu.base_url', ''),
            ],
        );
        $sidecar->setInput($sidecarInput);
        $sidecar->setTimeout(null);

        $worker = new Process(
            [PHP_BINARY, base_path('artisan'), 'feishu:websocket-worker'],
            base_path(),
        );
        $worker->setInput($workerInput);
        $worker->setTimeout(null);

        $supervisor = new FeishuWebSocketSupervisor(
            $sidecar,
            $worker,
            $sidecarInput,
            $workerInput,
            $responder,
        );

        try {
            $this->info('正在启动飞书长连接监听…');
            $supervisor->run();
        } catch (Throwable $e) {
            Log::channel('agent')->error('feishu_websocket_process_failed', [
                'error' => $e->getMessage(),
            ]);
            $this->error('飞书长连接监听失败：'.$e->getMessage());
        }

        return self::FAILURE;
    }
}
