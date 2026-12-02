<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\FeishuWebSocketHandler;
use App\Agent\Integrations\FeishuWebSocketResponder;
use App\Agent\Integrations\FeishuWebSocketSupervisor;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class FeishuListenTest extends TestCase
{
    public function test_listener_refuses_to_start_in_webhook_mode(): void
    {
        config([
            'services.feishu.event_mode' => 'webhook',
            'services.feishu.app_id' => 'cli_test',
            'services.feishu.app_secret' => 'secret',
        ]);

        $this->artisan('feishu:listen')->assertExitCode(Command::FAILURE);
    }

    public function test_websocket_mode_requires_an_app_id(): void
    {
        config([
            'services.feishu.event_mode' => 'websocket',
            'services.feishu.app_id' => '',
            'services.feishu.app_secret' => 'secret',
        ]);

        $this->artisan('feishu:listen')->assertExitCode(Command::FAILURE);
    }

    public function test_websocket_mode_requires_an_app_secret(): void
    {
        config([
            'services.feishu.event_mode' => 'websocket',
            'services.feishu.app_id' => 'cli_test',
            'services.feishu.app_secret' => '',
        ]);

        $this->artisan('feishu:listen')->assertExitCode(Command::FAILURE);
    }

    public function test_message_requests_use_the_worker_without_blocking_card_responses(): void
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
        $messageLine = json_encode($message, JSON_THROW_ON_ERROR);
        $cardLine = json_encode($card, JSON_THROW_ON_ERROR);
        $messageResponse = json_encode(['id' => 'message-1', 'ok' => true, 'result' => null], JSON_THROW_ON_ERROR);

        $sidecar = new FeishuListenFakeProcess;
        $sidecar->runningStates = [true, false];
        $sidecar->outputs = [$messageLine."\n".$cardLine."\n"];

        $worker = new FeishuListenFakeProcess;
        $worker->runningStates = [true, true];
        $worker->outputs = ['', $messageResponse."\n"];

        $sidecarInput = new FeishuListenRecordingInputStream;
        $workerInput = new FeishuListenRecordingInputStream;
        $handler = $this->createMock(FeishuWebSocketHandler::class);
        $handler->expects($this->once())->method('handle')->with($card['data'])->willReturn($toast);

        $supervisor = new FeishuWebSocketSupervisor(
            $sidecar,
            $worker,
            $sidecarInput,
            $workerInput,
            new FeishuWebSocketResponder($handler),
        );

        try {
            $supervisor->run();
            $this->fail('The supervisor must stop when the sidecar exits.');
        } catch (RuntimeException) {
            // The clean sidecar shutdown ends this finite test run.
        }

        $this->assertSame([$messageLine."\n"], $workerInput->writes);
        $this->assertCount(2, $sidecarInput->writes);
        $this->assertSame(
            ['id' => 'card-1', 'ok' => true, 'result' => $toast],
            json_decode($sidecarInput->writes[0], true, 512, JSON_THROW_ON_ERROR),
        );
        $this->assertSame($messageResponse."\n", $sidecarInput->writes[1]);
    }

    public function test_supervisor_clears_both_process_output_buffers_after_reading(): void
    {
        $sidecar = new FeishuListenFakeProcess;
        $sidecar->runningStates = [true, false];
        $sidecar->errorOutputs = ["sidecar warning\n"];

        $worker = new FeishuListenFakeProcess;
        $worker->runningStates = [true, true];
        $worker->errorOutputs = ["worker warning\n"];

        $supervisor = new FeishuWebSocketSupervisor(
            $sidecar,
            $worker,
            new FeishuListenRecordingInputStream,
            new FeishuListenRecordingInputStream,
            new FeishuWebSocketResponder($this->createMock(FeishuWebSocketHandler::class)),
        );

        try {
            $supervisor->run();
        } catch (RuntimeException) {
            // The fake sidecar exits after two polling iterations.
        }

        $this->assertSame(2, $sidecar->outputClears);
        $this->assertSame(2, $sidecar->errorOutputClears);
        $this->assertSame(2, $worker->outputClears);
        $this->assertSame(2, $worker->errorOutputClears);
    }

    public function test_clean_sidecar_exit_is_a_failure_and_closes_both_processes(): void
    {
        $sidecar = new FeishuListenFakeProcess;
        $sidecar->runningStates = [false];
        $sidecar->exitCode = 0;
        $worker = new FeishuListenFakeProcess;
        $worker->runningStates = [true];
        $sidecarInput = new FeishuListenRecordingInputStream;
        $workerInput = new FeishuListenRecordingInputStream;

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
        $this->assertTrue($sidecar->stopped);
        $this->assertTrue($worker->stopped);
    }

    public function test_worker_exit_stops_the_listener(): void
    {
        $sidecar = new FeishuListenFakeProcess;
        $sidecar->runningStates = [true];
        $worker = new FeishuListenFakeProcess;
        $worker->runningStates = [false];
        $worker->exitCode = 1;

        $supervisor = new FeishuWebSocketSupervisor(
            $sidecar,
            $worker,
            new FeishuListenRecordingInputStream,
            new FeishuListenRecordingInputStream,
            new FeishuWebSocketResponder($this->createMock(FeishuWebSocketHandler::class)),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('飞书消息 worker 已退出（code: 1）。');
        $supervisor->run();
    }

    public function test_invalid_event_mode_is_rejected_with_a_clear_message(): void
    {
        config([
            'services.feishu.event_mode' => 'WebSocket',
            'services.feishu.app_id' => 'cli_ab854af73eb81d17',
            'services.feishu.app_secret' => 'secret',
        ]);

        $this->artisan('feishu:listen')
            ->expectsOutput('FEISHU_EVENT_MODE 仅支持 webhook 或 websocket，当前值：[WebSocket]。')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_message_backlog_is_capped_and_rejected_with_an_error(): void
    {
        $requests = [];

        for ($i = 1; $i <= FeishuWebSocketSupervisor::MAX_PENDING_MESSAGES + 1; $i++) {
            $requests[] = [
                'id' => "message-{$i}",
                'data' => ['event_id' => "evt-{$i}", 'event_type' => 'im.message.receive_v1'],
            ];
        }

        $lines = implode('', array_map(
            fn (array $request): string => json_encode($request, JSON_THROW_ON_ERROR)."\n",
            $requests,
        ));

        $sidecar = new FeishuListenFakeProcess;
        $sidecar->runningStates = [true, false];
        $sidecar->outputs = [$lines];

        $worker = new FeishuListenFakeProcess;
        $worker->runningStates = [true, true];

        $sidecarInput = new FeishuListenRecordingInputStream;
        $workerInput = new FeishuListenRecordingInputStream;

        $supervisor = new FeishuWebSocketSupervisor(
            $sidecar,
            $worker,
            $sidecarInput,
            $workerInput,
            new FeishuWebSocketResponder($this->createMock(FeishuWebSocketHandler::class)),
        );

        try {
            $supervisor->run();
            $this->fail('The supervisor must stop when the sidecar exits.');
        } catch (RuntimeException) {
            // The fake sidecar shutdown ends this finite test run.
        }

        $this->assertCount(FeishuWebSocketSupervisor::MAX_PENDING_MESSAGES, $workerInput->writes);
        $this->assertCount(1, $sidecarInput->writes);

        $rejected = json_decode($sidecarInput->writes[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('message-'.(FeishuWebSocketSupervisor::MAX_PENDING_MESSAGES + 1), $rejected['id']);
        $this->assertFalse($rejected['ok']);
    }

    public function test_route_failures_do_not_stop_the_supervisor_loop(): void
    {
        $card = [
            'id' => 'card-1',
            'data' => ['event_id' => 'evt-card', 'event_type' => 'card.action.trigger'],
        ];

        $sidecar = new FeishuListenFakeProcess;
        $sidecar->runningStates = [true, false];
        $sidecar->outputs = [json_encode($card, JSON_THROW_ON_ERROR)."\n"];

        $worker = new FeishuListenFakeProcess;
        $worker->runningStates = [true, true];

        $sidecarInput = new FeishuListenRecordingInputStream;
        $sidecarInput->failOnWrite = true;

        $handler = $this->createMock(FeishuWebSocketHandler::class);
        $handler->method('handle')->willReturn(['toast' => ['type' => 'info', 'content' => 'ok']]);

        $supervisor = new FeishuWebSocketSupervisor(
            $sidecar,
            $worker,
            $sidecarInput,
            new FeishuListenRecordingInputStream,
            new FeishuWebSocketResponder($handler),
        );

        try {
            $supervisor->run();
            $this->fail('The supervisor must still fail when the sidecar exits.');
        } catch (RuntimeException $e) {
            $this->assertSame('飞书长连接进程已退出（code: 0）。', $e->getMessage());
        }
    }

    public function test_worker_command_returns_card_toast_as_ndjson(): void
    {
        $request = json_encode([
            'id' => 'card-worker',
            'data' => ['event_type' => 'card.action.trigger', 'action' => ['value' => []]],
        ], JSON_THROW_ON_ERROR)."\n";
        $process = new Process(
            [PHP_BINARY, base_path('artisan'), 'feishu:websocket-worker'],
            base_path(),
        );
        $process->setInput($request);
        $process->setTimeout(10);
        $process->mustRun();

        $response = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([
            'id' => 'card-worker',
            'ok' => true,
            'result' => ['toast' => ['type' => 'info', 'content' => '暂不支持该操作']],
        ], $response);
    }
}

class FeishuListenFakeProcess extends Process
{
    /** @var array<int, bool> */
    public array $runningStates = [false];

    /** @var array<int, string> */
    public array $outputs = [];

    /** @var array<int, string> */
    public array $errorOutputs = [];

    public int $outputClears = 0;

    public int $errorOutputClears = 0;

    public ?int $exitCode = 0;

    public bool $stopped = false;

    public function __construct()
    {
        parent::__construct(['fake']);
    }

    public function start(?callable $callback = null, array $env = []): void {}

    public function isRunning(): bool
    {
        return array_shift($this->runningStates) ?? false;
    }

    public function getIncrementalOutput(): string
    {
        return array_shift($this->outputs) ?? '';
    }

    public function clearOutput(): static
    {
        $this->outputClears++;

        return $this;
    }

    public function getIncrementalErrorOutput(): string
    {
        return array_shift($this->errorOutputs) ?? '';
    }

    public function clearErrorOutput(): static
    {
        $this->errorOutputClears++;

        return $this;
    }

    public function getExitCode(): ?int
    {
        return $this->exitCode;
    }

    public function stop(float $timeout = 10, ?int $signal = null): ?int
    {
        $this->stopped = true;

        return $this->exitCode;
    }
}

class FeishuListenRecordingInputStream extends InputStream
{
    /** @var array<int, string> */
    public array $writes = [];

    public bool $failOnWrite = false;

    public function write(mixed $input): void
    {
        if ($this->failOnWrite) {
            throw new RuntimeException('Sidecar stdin is closed.');
        }

        $this->writes[] = $input;
    }
}
