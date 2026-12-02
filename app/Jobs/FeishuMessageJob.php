<?php

namespace App\Jobs;

use App\Agent\Integrations\CurrentStoreManager;
use App\Agent\Integrations\FeishuCardBuilder;
use App\Agent\Integrations\FeishuClient;
use App\Agent\ServiceDesk;
use App\Agent\ToolRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 异步处理一条飞书消息并回复。
 *
 * Webhook 只负责收消息和入队，真正的模型调用在这里执行，避免超过飞书 3 秒超时。
 * 携带 $command 时走工具快速路径（/order、/product），不经过模型。
 */
class FeishuMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // 模型重新生成会重复写会话，这里不做自动重试
    public int $tries = 1;

    public int $timeout = 180;

    /**
     * @param  array{name: string, tool?: string, args?: array<string, string>}|null  $command
     */
    public function __construct(
        public string $sessionId,
        public string $input,
        public string $chatId,
        public string $messageId,
        public ?array $command = null,
    ) {}

    public function handle(
        ServiceDesk $desk,
        FeishuClient $client,
        FeishuCardBuilder $cards,
        ToolRegistry $tools,
        CurrentStoreManager $stores,
    ): void {
        try {
            // 消息通道仍可能走 /order、/product 快速路径，这里统一补一次默认站点注入
            $stores->applyDefault($this->sessionId);

            if ($this->command !== null) {
                $this->runCommand($client, $cards, $tools);

                return;
            }

            $toolResults = [];
            $handoff = false;

            $result = $desk->handle(
                $this->sessionId,
                $this->input,
                null,
                function (string $name, string $arguments, array $result) use (&$toolResults): void {
                    $toolResults[$name] = $result;
                },
                null,
                function () use (&$handoff): void {
                    $handoff = true;
                },
            );

            $answer = $result['answer'];
            $card = $handoff
                ? $cards->handoffCard($result)
                : $cards->fromToolResults($toolResults, $answer);

            if ($card !== null) {
                $client->replyCard($this->messageId, $card);
            } else {
                $client->replyText($this->messageId, $answer);
            }
        } catch (Throwable $e) {
            Log::channel('agent')->error('feishu_message_job_failed', [
                'session_id' => $this->sessionId,
                'error' => $e->getMessage(),
            ]);

            $this->replySafely($client, '抱歉，处理这条消息时出错了，请稍后再试。');
        }
    }

    public function failed(Throwable $e): void
    {
        Log::channel('agent')->error('feishu_message_job_failed', [
            'session_id' => $this->sessionId,
            'error' => $e->getMessage(),
        ]);
    }

    private function runCommand(
        FeishuClient $client,
        FeishuCardBuilder $cards,
        ToolRegistry $tools,
    ): void {
        $tool = (string) ($this->command['tool'] ?? '');
        $args = $this->command['args'] ?? [];

        $result = $tools->execute($tool, $args, $this->sessionId);

        $card = match ($tool) {
            'search_product' => $cards->productCard($result),
            'query_order' => $cards->orderCard($result),
            default => null,
        };

        if ($card !== null) {
            $client->replyCard($this->messageId, $card);

            return;
        }

        $client->replyText($this->messageId, $this->commandText($result));
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function commandText(array $result): string
    {
        if (isset($result['error'])) {
            return '查询失败：'.$result['error'];
        }

        $text = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return $text === false ? '查询完成。' : $text;
    }

    private function replySafely(FeishuClient $client, string $text): void
    {
        try {
            $client->replyText($this->messageId, $text);
        } catch (Throwable $e) {
            Log::channel('agent')->error('feishu_reply_failed', [
                'session_id' => $this->sessionId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
