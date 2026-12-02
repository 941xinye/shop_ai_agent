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
/**
 * 飞书长连接（WebSocket）监听命令。
 *
 * 启动一个 Node sidecar 进程运行官方 SDK 接收飞书事件，同时拉起一个
 * PHP artisan worker 子进程处理消息；二者通过 stdin/stdout 管道通信，
 * 由 FeishuWebSocketSupervisor 统一保活与转发。仅在 FEISHU_EVENT_MODE=websocket 时可用。
 */
class FeishuListen extends Command
{
    /**
     * 启动飞书长连接监听。
     *
     * 校验配置后拉起 sidecar 与 worker 两个子进程，交给 supervisor 常驻运行。
     *
     * @param  FeishuWebSocketResponder  $responder  消息响应处理器（注入到 supervisor 与 worker）
     * @return int 正常情况下 supervisor 常驻不返回；异常退出时返回 self::FAILURE
     */
    public function handle(FeishuWebSocketResponder $responder): int
    {
        $mode = (string) config('services.feishu.event_mode', '');

        // 事件模式配置校验：仅 webhook / websocket 合法，其余直接失败退出
        if (! in_array($mode, ['webhook', 'websocket'], true)) {
            $this->error("FEISHU_EVENT_MODE 仅支持 webhook 或 websocket，当前值：[{$mode}]。");

            return self::FAILURE;
        }

        // webhook 模式走 HTTP 回调，不需要长连接监听，拒绝启动
        if ($mode !== 'websocket') {
            $this->error('仅 FEISHU_EVENT_MODE=websocket 时可启动飞书长连接监听。');

            return self::FAILURE;
        }

        $appId = (string) config('services.feishu.app_id', '');
        $appSecret = (string) config('services.feishu.app_secret', '');

        // 缺少 app_id / app_secret：不拉起进程，直接失败退出
        if ($appId === '' || $appSecret === '') {
            $this->error('启动飞书长连接前，请配置 FEISHU_APP_ID 和 FEISHU_APP_SECRET。');

            return self::FAILURE;
        }

        // 校验 app_id 格式，避免子进程启动后才因配置错误反复崩溃
        if (preg_match('/^cli_[0-9a-fA-F]{16}$/', $appId) !== 1) {
            $this->error('FEISHU_APP_ID 格式不正确，应为 cli_ 加 16 位十六进制字符。');

            return self::FAILURE;
        }

        $sidecarInput = new InputStream;
        $workerInput = new InputStream;
        // Node sidecar：运行官方 SDK 维护飞书长连接，把收到的事件逐行写到 stdout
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
        // 取消进程超时：长连接需要常驻，由 supervisor 负责保活与重启
        $sidecar->setTimeout(null);

        // PHP worker：从 stdin 读取 sidecar 转发的事件，处理后把响应写回 stdout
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
            // 阻塞运行：supervisor 内部负责 sidecar/worker 的保活、消息转发与超时退出
            $supervisor->run();
        } catch (Throwable $e) {
            // supervisor 异常退出（如 sidecar/worker 崩溃无法恢复）：记日志并提示
            Log::channel('agent')->error('feishu_websocket_process_failed', [
                'error' => $e->getMessage(),
            ]);
            $this->error('飞书长连接监听失败：'.$e->getMessage());
        }

        // 走到这里说明监听已退出，统一以失败状态结束命令
        return self::FAILURE;
    }
}
