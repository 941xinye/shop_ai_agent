<?php

namespace App\Agent\Integrations;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Throwable;

class FeishuWebSocketSupervisor
{
    public const MAX_PENDING_MESSAGES = 100;

    /** @var array<string, true> */
    private array $pendingMessages = [];

    private string $workerBuffer = '';

    public function __construct(
        private readonly Process $sidecar,
        private readonly Process $worker,
        private readonly InputStream $sidecarInput,
        private readonly InputStream $workerInput,
        private readonly FeishuWebSocketResponder $responder,
    ) {}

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

    private function logOutput(string $channel, string $output): void
    {
        if (trim($output) === '') {
            return;
        }

        Log::channel('agent')->info($channel, ['output' => trim($output)]);
    }
}
