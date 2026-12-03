<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\FeishuBot;
use App\Agent\Integrations\FeishuClient;
use App\Agent\Integrations\FeishuWebSocketHandler;
use App\Jobs\FeishuMessageJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class FeishuWebSocketHandlerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Cache::flush();
    }

    public function test_flat_message_event_is_dispatched_to_the_existing_queue(): void
    {
        $result = $this->handler()->handle($this->messageData());

        $this->assertNull($result);
        Queue::assertPushed(
            FeishuMessageJob::class,
            fn (FeishuMessageJob $job): bool => $job->sessionId === 'feishu_oc_chat_ou_user'
                && $job->input === 'A1001 到哪了'
                && $job->chatId === 'oc_chat'
                && $job->messageId === 'om_msg',
        );
    }

    public function test_duplicate_message_event_id_is_dispatched_only_once(): void
    {
        $data = $this->messageData();

        $this->handler()->handle($data);
        $this->handler()->handle($data);

        Queue::assertPushed(FeishuMessageJob::class, 1);
    }

    public function test_flat_card_action_returns_the_existing_toast_and_dispatches_the_query(): void
    {
        $result = $this->handler()->handle([
            'event_id' => 'evt-card',
            'event_type' => 'card.action.trigger',
            'token' => 'verify-token',
            'create_time' => '1700000000000',
            'tenant_key' => 'tenant-key',
            'app_id' => 'cli_test',
            'action' => ['value' => ['query' => 'A1001 到哪了']],
            'context' => [
                'open_chat_id' => 'oc_chat',
                'open_message_id' => 'om_msg',
            ],
            'operator' => ['open_id' => 'ou_user'],
        ]);

        $this->assertSame([
            'toast' => ['type' => 'info', 'content' => '正在处理，请稍候…'],
        ], $result);
        Queue::assertPushed(
            FeishuMessageJob::class,
            fn (FeishuMessageJob $job): bool => $job->sessionId === 'feishu_oc_chat_ou_user'
                && $job->input === 'A1001 到哪了'
                && $job->chatId === 'oc_chat'
                && $job->messageId === 'om_msg',
        );
    }

    public function test_failed_message_is_rejected_and_can_be_retried(): void
    {
        $client = Mockery::mock(FeishuClient::class);
        $client->shouldReceive('replyText')
            ->once()
            ->with('om_msg', FeishuBot::HELP_TEXT)
            ->andThrow(new RuntimeException('Feishu unavailable'));
        $client->shouldReceive('replyText')
            ->once()
            ->with('om_msg', FeishuBot::HELP_TEXT)
            ->andReturn(['ok' => true]);
        $this->app->instance(FeishuClient::class, $client);

        $data = $this->messageData();
        $data['event_id'] = 'evt-retry';
        $data['message']['content'] = json_encode(['text' => '/help'], JSON_THROW_ON_ERROR);

        $exception = null;

        try {
            $this->handler()->handle($data);
        } catch (RuntimeException $e) {
            $exception = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $exception, 'A failed WebSocket message must not be acknowledged.');
        $this->assertSame('Feishu unavailable', $exception->getMessage());

        $this->handler()->handle($data);
    }

    public function test_failed_card_action_releases_the_event_and_can_be_retried(): void
    {
        $data = $this->cardData('evt-card-retry');
        $broken = $data;
        $broken['context'] = ['open_chat_id' => new \stdClass, 'open_message_id' => 'om_msg'];

        $result = $this->handler()->handle($broken);

        $this->assertSame([
            'toast' => ['type' => 'error', 'content' => '处理失败，请稍后再试'],
        ], $result);
        Queue::assertNothingPushed();

        $this->assertSame([
            'toast' => ['type' => 'info', 'content' => '正在处理，请稍候…'],
        ], $this->handler()->handle($data));
        Queue::assertPushed(FeishuMessageJob::class, 1);
    }

    public function test_card_without_query_does_not_consume_the_event_id(): void
    {
        $data = $this->cardData('evt-card-empty');
        $data['action'] = ['value' => []];

        $this->assertSame([
            'toast' => ['type' => 'info', 'content' => '暂不支持该操作'],
        ], $this->handler()->handle($data));

        $data['action'] = ['value' => ['query' => 'A1001 到哪了']];

        $this->assertSame([
            'toast' => ['type' => 'info', 'content' => '正在处理，请稍候…'],
        ], $this->handler()->handle($data));
        Queue::assertPushed(FeishuMessageJob::class, 1);
    }

    public function test_unknown_event_type_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->handler()->handle(['event_type' => 'unknown.event']);
    }

    private function handler(): FeishuWebSocketHandler
    {
        return app(FeishuWebSocketHandler::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function cardData(string $eventId): array
    {
        return [
            'event_id' => $eventId,
            'event_type' => 'card.action.trigger',
            'token' => 'verify-token',
            'create_time' => '1700000000000',
            'tenant_key' => 'tenant-key',
            'app_id' => 'cli_test',
            'action' => ['value' => ['query' => 'A1001 到哪了']],
            'context' => [
                'open_chat_id' => 'oc_chat',
                'open_message_id' => 'om_msg',
            ],
            'operator' => ['open_id' => 'ou_user'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function messageData(): array
    {
        return [
            'event_id' => 'evt-message',
            'event_type' => 'im.message.receive_v1',
            'token' => 'verify-token',
            'create_time' => '1700000000000',
            'tenant_key' => 'tenant-key',
            'app_id' => 'cli_test',
            'sender' => ['sender_id' => ['open_id' => 'ou_user']],
            'message' => [
                'message_id' => 'om_msg',
                'chat_id' => 'oc_chat',
                'message_type' => 'text',
                'content' => json_encode(['text' => 'A1001 到哪了'], JSON_UNESCAPED_UNICODE),
            ],
        ];
    }
}
