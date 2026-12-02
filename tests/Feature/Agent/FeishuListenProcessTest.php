<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\FeishuWebSocketHandler;
use App\Agent\Integrations\FeishuWebSocketResponder;
use App\Agent\Integrations\FeishuWebSocketSupervisor;
use Illuminate\Console\Command;
use Mockery;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * 用真实 Symfony Process + 真实 PHP 子进程覆盖进程监管行为，
 * 不依赖 Node、网络或飞书凭证。
 */
class FeishuListenProcessTest extends TestCase
{
    private string $sidecarSink;

    private string $workerSink;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sidecarSink = $this->tempFile('feishu-ws-sidecar-');
        $this->workerSink = $this->tempFile('feishu-ws-worker-');
    }

    protected function tearDown(): void
    {
        foreach ([$this->sidecarSink, $this->workerSink] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        Mockery::close();

        parent::tearDown();
    }

    public function test_slow_message_worker_does_not_delay_the_card_response(): void
    {
        $message = [
            'id' => 'message-1',
            'data' => ['event_id' => 'evt-message', 'event_type' => 'im.message.receive_v1'],
        ];
        $card = [
            'id' => 'card-1',
            'data' => ['event_id' => 'evt-card', 'event_type' => 'card.action.trigger'],
        ];
        $toast = ['toast' => ['type' => 'info', 'content' => '正在处理，请稍候…']];

        $handler = Mockery::mock(FeishuWebSocketHandler::class);
        $handler->shouldReceive('handle')->once()->with($card['data'])->andReturn($toast);

        [$sidecar, $sidecarInput, $worker, $workerInput] = $this->realProcesses(
            requests: [$message, $card],
            expectedResponses: 2,
            workerDelayMs: 2000,
        );

        $supervisor = new FeishuWebSocketSupervisor(
            $sidecar,
            $worker,
            $sidecarInput,
            $workerInput,
            new FeishuWebSocketResponder($handler),
        );

        $startedAt = microtime(true);
        $failure = null;

        try {
            $supervisor->run();
        } catch (RuntimeException $e) {
            $failure = $e;
        }

        $this->assertNotNull($failure, 'The supervisor must fail when the sidecar exits.');
        $this->assertStringContainsString('飞书长连接进程已退出', $failure->getMessage());

        $lines = $this->sidecarResponses();
        $this->assertCount(2, $lines);

        [$cardAt, $cardResponse] = $lines[0];
        $cardPayload = json_decode($cardResponse, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('card-1', $cardPayload['id']);
        $this->assertTrue($cardPayload['ok']);
        $this->assertSame($toast, $cardPayload['result']);

        [$messageAt, $messageResponse] = $lines[1];
        $messagePayload = json_decode($messageResponse, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('message-1', $messagePayload['id']);
        $this->assertTrue($messagePayload['ok']);

        // 卡片先响应，且明显早于 worker 的 2 秒延迟；消息响应必须真的等完了延迟。
        $this->assertLessThan(1.2, (float) $cardAt - $startedAt);
        $this->assertGreaterThanOrEqual(1.8, (float) $messageAt - $startedAt);
        $this->assertSame([$message], $this->workerRequests());
    }

    public function test_real_worker_exit_fails_the_listener(): void
    {
        $sidecarInput = new InputStream;
        $sidecar = $this->process([PHP_BINARY, '-r', 'sleep(10);'], $sidecarInput);

        $workerInput = new InputStream;
        $worker = $this->process([PHP_BINARY, '-r', 'exit(3);'], $workerInput);

        $supervisor = new FeishuWebSocketSupervisor(
            $sidecar,
            $worker,
            $sidecarInput,
            $workerInput,
            new FeishuWebSocketResponder($this->createMock(FeishuWebSocketHandler::class)),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('飞书消息 worker 已退出（code: 3）。');

        $supervisor->run();
    }

    public function test_real_sidecar_exit_fails_the_listener_and_closes_both_inputs(): void
    {
        $sidecarInput = new InputStream;
        $sidecar = $this->process([PHP_BINARY, '-r', 'exit(0);'], $sidecarInput);

        $workerInput = new InputStream;
        $worker = $this->process([PHP_BINARY, '-r', 'sleep(10);'], $workerInput);

        $supervisor = new FeishuWebSocketSupervisor(
            $sidecar,
            $worker,
            $sidecarInput,
            $workerInput,
            new FeishuWebSocketResponder($this->createMock(FeishuWebSocketHandler::class)),
        );

        try {
            $supervisor->run();
            $this->fail('A long-running listener must not report success when its sidecar exits.');
        } catch (RuntimeException $e) {
            $this->assertSame('飞书长连接进程已退出（code: 0）。', $e->getMessage());
        }

        $this->assertTrue($sidecarInput->isClosed());
        $this->assertTrue($workerInput->isClosed());
    }

    public function test_real_listener_command_exits_failure_when_the_sidecar_dies(): void
    {
        $process = new Process(
            [PHP_BINARY, base_path('artisan'), 'feishu:listen'],
            base_path(),
            [
                'FEISHU_EVENT_MODE' => 'websocket',
                'FEISHU_APP_ID' => 'cli_ab854af73eb81d17',
                'FEISHU_APP_SECRET' => 'test-secret',
                // PHP 会把 .mjs 当成内联 HTML 原样输出并以 0 退出，
                // 用来模拟 sidecar 正常退出：常驻命令仍必须失败。
                'FEISHU_WS_NODE_BINARY' => PHP_BINARY,
            ],
        );
        $process->setTimeout(60);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(Command::FAILURE, $process->getExitCode(), $output);
        $this->assertStringContainsString('飞书长连接进程已退出（code: 0）', $output);
    }

    public function test_invalid_app_id_format_fails_before_starting_the_sidecar(): void
    {
        $process = new Process(
            [PHP_BINARY, base_path('artisan'), 'feishu:listen'],
            base_path(),
            [
                'FEISHU_EVENT_MODE' => 'websocket',
                'FEISHU_APP_ID' => 'cli_test',
                'FEISHU_APP_SECRET' => 'test-secret',
                'FEISHU_WS_NODE_BINARY' => PHP_BINARY,
            ],
        );
        $process->setTimeout(30);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(Command::FAILURE, $process->getExitCode(), $output);
        $this->assertStringContainsString('FEISHU_APP_ID', $output);
        $this->assertStringContainsString('格式', $output);
    }

    public function test_listener_with_real_node_exits_failure_when_connection_fails(): void
    {
        $process = new Process(
            [PHP_BINARY, base_path('artisan'), 'feishu:listen'],
            base_path(),
            [
                'FEISHU_EVENT_MODE' => 'websocket',
                'FEISHU_APP_ID' => 'cli_ab854af73eb81d17',
                'FEISHU_APP_SECRET' => 'test-secret',
                // 本地拒绝连接，覆盖真实 Node 启动与连接失败路径
                'FEISHU_BASE_URL' => 'http://127.0.0.1:1',
                'FEISHU_WS_READY_TIMEOUT_MS' => '800',
            ],
        );
        $process->setTimeout(30);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();

        $this->assertSame(Command::FAILURE, $process->getExitCode(), $output);
        $this->assertStringContainsString('飞书长连接进程已退出（code: 1）', $output);
    }

    /**
     * @param  array<int, array<string, mixed>>  $requests
     * @return array{0: Process, 1: InputStream, 2: Process, 3: InputStream}
     */
    private function realProcesses(array $requests, int $expectedResponses, int $workerDelayMs): array
    {
        $sidecarInput = new InputStream;
        $sidecar = $this->process([
            PHP_BINARY,
            base_path('tests/Fixtures/Feishu/fake-sidecar.php'),
            json_encode($requests, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $this->sidecarSink,
            (string) $expectedResponses,
        ], $sidecarInput);

        $workerInput = new InputStream;
        $worker = $this->process([
            PHP_BINARY,
            base_path('tests/Fixtures/Feishu/fake-worker.php'),
            (string) $workerDelayMs,
            $this->workerSink,
        ], $workerInput);

        return [$sidecar, $sidecarInput, $worker, $workerInput];
    }

    /**
     * @param  array<int, string>  $command
     */
    private function process(array $command, InputStream $input): Process
    {
        $process = new Process($command, base_path());
        $process->setInput($input);
        $process->setTimeout(20);

        return $process;
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    private function sidecarResponses(): array
    {
        $contents = trim((string) file_get_contents($this->sidecarSink));

        if ($contents === '') {
            return [];
        }

        return array_map(
            fn (string $line): array => explode("\t", $line, 2),
            explode("\n", $contents),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function workerRequests(): array
    {
        $contents = trim((string) file_get_contents($this->workerSink));

        if ($contents === '') {
            return [];
        }

        return array_map(
            fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            explode("\n", $contents),
        );
    }

    private function tempFile(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        $this->assertIsString($path);

        return $path;
    }
}
