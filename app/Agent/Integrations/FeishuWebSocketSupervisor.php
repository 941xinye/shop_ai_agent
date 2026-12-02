<?php

namespace App\Agent\Integrations;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * 飞书长连接监督进程：桥接 Node sidecar 与 PHP worker 两个子进程。
 *
 * 数据流：
 * - sidecar（Node SDK）的 stdout 事件行 → 按行路由：消息事件转发给 PHP worker 处理，
 *   其他（如卡片回包请求）由 {@see FeishuWebSocketResponder} 直接回包；
 * - worker 的 stdout 回包 → 写回 sidecar stdin，并据此清理 pending 消息计数；
 * - 任一子进程退出即抛出异常，由上层（FeishuListen）记日志后由 supervisor 重启。
 *
 * 通过 pendingMessages 限制未完成消息的最大并发，防止 worker 消费不及时导致积压失控。
 */
class FeishuWebSocketSupervisor
{
    /** 待 worker 确认完成的消息数上限，超过则拒绝新消息并回包告知 backlog 满。 */
    public const MAX_PENDING_MESSAGES = 100;

    /** @var array<string, true> */
    private array $pendingMessages = [];

    private string $workerBuffer = '';

    /**
     * @param  Process  $sidecar  Node SDK 长连接子进程
     * @param  Process  $worker  PHP 消息处理子进程（feishu:websocket-worker）
     * @param  InputStream  $sidecarInput  写入 sidecar stdin 的流
     * @param  InputStream  $workerInput  写入 worker stdin 的流
     * @param  FeishuWebSocketResponder  $responder  非消息事件的回包构造器
     */
    public function __construct(
        private readonly Process $sidecar,
        private readonly Process $worker,
        private readonly InputStream $sidecarInput,
        private readonly InputStream $workerInput,
        private readonly FeishuWebSocketResponder $responder,
    ) {}

    /**
     * 启动两个子进程并进入事件循环：持续读取双方增量输出，路由消息/回包、记录日志，
     * 任一进程退出或无活动时休眠 10ms 避免空转。异常或退出时在 finally 中关闭流并停止进程。
     * 该方法正常情况下不返回（由外层 supervisor 常驻保活）。
     */
    public function run(): void
    {
        $buffer = '';

        try {
            $this->sidecar->start();
            $this->worker->start();

            while (true) {
                $sidecarRunning = $this->sidecar->isRunning();
                $workerRunning = $this->worker->isRunning();

                $output = $this->sidecar->getIncrementalOutput();
                $this->sidecar->clearOutput();
                $errorOutput = $this->sidecar->getIncrementalErrorOutput();
                $this->sidecar->clearErrorOutput();
                $workerOutput = $this->worker->getIncrementalOutput();
                $this->worker->clearOutput();
                $workerErrorOutput = $this->worker->getIncrementalErrorOutput();
                $this->worker->clearErrorOutput();

                if ($output !== '') {
                    $buffer .= $output;
                    $lines = explode("\n", $buffer);
                    $buffer = array_pop($lines) ?? '';

                    foreach ($lines as $line) {
                        $this->safeRoute($line);
                    }
                }

                if ($workerOutput !== '') {
                    $this->sidecarInput->write($workerOutput);
                    $this->trackCompletedMessages($workerOutput);
                }

                $this->logOutput('feishu_websocket_sidecar', $errorOutput);
                $this->logOutput('feishu_websocket_worker', $workerErrorOutput);

                if (! $workerRunning) {
                    $exitCode = $this->worker->getExitCode();

                    throw new RuntimeException("飞书消息 worker 已退出（code: {$exitCode}）。");
                }

                if (! $sidecarRunning) {
                    if (trim($buffer) !== '') {
                        $this->safeRoute($buffer);
                    }

                    $exitCode = $this->sidecar->getExitCode();

                    throw new RuntimeException("飞书长连接进程已退出（code: {$exitCode}）。");
                }

                if ($output === '' && $errorOutput === '' && $workerOutput === '' && $workerErrorOutput === '') {
                    usleep(10000);
                }
            }
        } finally {
            $this->sidecarInput->close();
            $this->workerInput->close();
            $this->worker->stop(0);
            $this->sidecar->stop(0);
        }
    }

    /**
     * 安全路由单行：路由异常仅记录到 agent 日志，不中断主循环（单行损坏不应拖垮整个长连接）。
     *
     * @param  string  $line  sidecar 输出的一行文本
     */
    private function safeRoute(string $line): void
    {
        try {
            $this->route($line);
        } catch (Throwable $e) {
            Log::channel('agent')->error('feishu_websocket_route_failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 路由 sidecar 的一行输出：
     * - 空行忽略（心跳/空白）；
     * - im.message.receive_v1 消息事件：若 pending 已满则回包错误并丢弃，否则记入 pending 并转发给 worker；
     * - 其他（卡片动作回包请求等）交给 responder 构造回包，非空时写回 sidecar。
     *
     * @param  string  $line  一行 JSON 文本
     */
    private function route(string $line): void
    {
        if (trim($line) === '') {
            return;
        }

        $request = json_decode($line, true);
        $data = is_array($request) ? ($request['data'] ?? null) : null;

        if (is_array($data) && ($data['event_type'] ?? null) === 'im.message.receive_v1') {
            $id = is_array($request) ? ($request['id'] ?? null) : null;

            if (count($this->pendingMessages) >= self::MAX_PENDING_MESSAGES) {
                Log::channel('agent')->warning('feishu_websocket_backlog_full', [
                    'pending' => count($this->pendingMessages),
                ]);

                if ($id !== null) {
                    $this->sidecarInput->write(json_encode([
                        'id' => $id,
                        'ok' => false,
                        'error' => 'Feishu message backlog is full.',
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
                }

                return;
            }

            $this->pendingMessages[(string) $id] = true;
            $this->workerInput->write($line."\n");

            return;
        }

        $response = $this->responder->respond($line);

        if ($response !== null) {
            $this->sidecarInput->write($response."\n");
        }
    }

    /**
     * 解析 worker 的输出流，按行识别回包中的 id，从 pendingMessages 中移除对应条目
     * （worker 输出可能被分片，故维护 $workerBuffer 拼接不完整行）。
     *
     * @param  string  $output  worker 的增量输出
     */
    private function trackCompletedMessages(string $output): void
    {
        $this->workerBuffer .= $output;
        $lines = explode("\n", $this->workerBuffer);
        $this->workerBuffer = array_pop($lines) ?? '';

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $response = json_decode($line, true);

            if (is_array($response) && array_key_exists('id', $response)) {
                unset($this->pendingMessages[(string) $response['id']]);
            }
        }
    }

    /**
     * 把子进程的非空输出写入 agent 日志（用于排查 sidecar/worker 的运行状态与错误）。
     *
     * @param  string  $channel  日志来源标识（如 feishu_websocket_sidecar）
     * @param  string  $output  子进程输出文本
     */
    private function logOutput(string $channel, string $output): void
    {
        if (trim($output) === '') {
            return;
        }

        Log::channel('agent')->info($channel, ['output' => trim($output)]);
    }
}
