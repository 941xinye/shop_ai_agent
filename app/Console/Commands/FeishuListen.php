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
        $mode = (string) config('services.feishu.event_mode', '');

        if (! in_array($mode, ['webhook', 'websocket'], true)) {
            $this->error("FEISHU_EVENT_MODE 仅支持 webhook 或 websocket，当前值：[{$mode}]。");

            return self::FAILURE;
        }

        if ($mode !== 'websocket') {
            $this->error('仅 FEISHU_EVENT_MODE=websocket 时可启动飞书长连接监听。');

            return self::FAILURE;
        }

        $appId = (string) config('services.feishu.app_id', '');
        $appSecret = (string) config('services.feishu.app_secret', '');

        if ($appId === '' || $appSecret === '') {
            $this->error('启动飞书长连接前，请配置 FEISHU_APP_ID 和 FEISHU_APP_SECRET。');

            return self::FAILURE;
        }

        if (preg_match('/^cli_[0-9a-fA-F]{16}$/', $appId) !== 1) {
            $this->error('FEISHU_APP_ID 格式不正确，应为 cli_ 加 16 位十六进制字符。');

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
                'FEISHU_WS_READY_TIMEOUT_MS' => (string) config('services.feishu.ws_ready_timeout_ms', 15000),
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
