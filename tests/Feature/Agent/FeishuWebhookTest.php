<?php

namespace Tests\Feature\Agent;

use App\Agent\SessionManager;
use App\Jobs\FeishuMessageJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FeishuWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'verify-token';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.feishu.app_id' => 'cli_test',
            'services.feishu.app_secret' => 'secret',
            'services.feishu.verification_token' => self::TOKEN,
            'services.feishu.encrypt_key' => '',
            'services.feishu.base_url' => 'https://open.feishu.test',
            'services.feishu.event_mode' => 'webhook',
        ]);

        Cache::flush();
    }

    public function test_listing_callbacks_require_authentication_even_in_local_mode(): void
    {
        $card = ['header' => ['event_type' => 'card.action.trigger', 'token' => self::TOKEN],
            'event' => ['action' => ['value' => ['action' => 'listing_approve']]]];
        config(['services.feishu.verification_token' => '']);
        $this->postJson('/webhook/feishu/card', $card)->assertForbidden();
        config(['services.feishu.verification_token' => self::TOKEN]);
        $this->postJson('/webhook/feishu/card', $card)->assertOk()->assertJsonPath('toast.type', 'error');
        config(['services.feishu.encrypt_key' => 'key']);
        $this->postJson('/webhook/feishu/card', $card)->assertForbidden();
        $timestamp = (string) time();
        $headers = ['X-Lark-Request-Timestamp' => $timestamp, 'X-Lark-Request-Nonce' => 'nonce',
            'X-Lark-Signature' => hash('sha256', $timestamp.'noncekey'.json_encode($card))];
        $this->postJson('/webhook/feishu/card', $card, $headers)->assertOk()->assertJsonPath('toast.type', 'error');
        $headers['X-Lark-Signature'] = 'bad';
        $this->postJson('/webhook/feishu/card', $card, $headers)->assertForbidden();
    }

    public function test_url_verification_echoes_the_challenge(): void
    {
        $this->postJson('/webhook/feishu', [
            'type' => 'url_verification',
            'challenge' => 'challenge-123',
            'token' => self::TOKEN,
        ])
            ->assertOk()
            ->assertJson(['challenge' => 'challenge-123']);
    }

    public function test_encrypted_url_verification_is_decrypted(): void
    {
        config(['services.feishu.encrypt_key' => 'encrypt-key']);

        $plain = json_encode([
            'type' => 'url_verification',
            'challenge' => 'encrypted-123',
            'token' => self::TOKEN,
        ], JSON_UNESCAPED_UNICODE);

        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', hash('sha256', 'encrypt-key', true), OPENSSL_RAW_DATA, $iv);

        $this->postJson('/webhook/feishu', ['encrypt' => base64_encode($iv.$cipher)])
            ->assertOk()
            ->assertJson(['challenge' => 'encrypted-123']);
    }

    public function test_message_event_is_dispatched_to_the_queue(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu', $this->messagePayload('A1001 到哪了'))
            ->assertOk()
            ->assertJson(['code' => 0]);

        Queue::assertPushed(
            FeishuMessageJob::class,
            fn (FeishuMessageJob $job): bool => $job->sessionId === 'feishu_oc_chat_ou_user'
                && $job->input === 'A1001 到哪了'
                && $job->chatId === 'oc_chat'
                && $job->messageId === 'om_msg',
        );
    }

    public function test_group_mentions_are_stripped_from_the_question(): void
    {
        Queue::fake();

        $payload = $this->messagePayload('@_user_1 有蓝牙耳机吗');
        $payload['event']['message']['mentions'] = [
            ['key' => '@_user_1', 'name' => '客服助手'],
        ];

        $this->postJson('/webhook/feishu', $payload)->assertOk();

        Queue::assertPushed(
            FeishuMessageJob::class,
            fn (FeishuMessageJob $job): bool => $job->input === '有蓝牙耳机吗',
        );
    }

    public function test_duplicate_event_id_is_ignored(): void
    {
        Queue::fake();

        $payload = $this->messagePayload('你好', 'evt-duplicate');

        $this->postJson('/webhook/feishu', $payload)->assertOk();
        $this->postJson('/webhook/feishu', $payload)->assertOk();

        Queue::assertPushed(FeishuMessageJob::class, 1);
    }

    public function test_invalid_verification_token_is_rejected(): void
    {
        Queue::fake();

        $payload = $this->messagePayload('你好');
        $payload['header']['token'] = 'wrong-token';

        $this->postJson('/webhook/feishu', $payload)->assertStatus(403);

        Queue::assertNothingPushed();
    }

    public function test_help_command_replies_immediately_without_queueing(): void
    {
        Queue::fake();
        $this->fakeFeishuReply();

        $this->postJson('/webhook/feishu', $this->messagePayload('/help'))->assertOk();

        Queue::assertNothingPushed();

        $helpText = null;

        Http::assertSent(function (Request $request) use (&$helpText): bool {
            if (! str_contains($request->url(), '/messages/om_msg/reply')) {
                return false;
            }

            $content = json_decode((string) $request['content'], true);
            $helpText = (string) ($content['text'] ?? '');

            return true;
        });

        $this->assertIsString($helpText);

        foreach (['物流轨迹', '详情、库存', '退货政策、优惠券', '查看或切换站点', '转人工', '快捷指令'] as $capability) {
            $this->assertStringContainsString($capability, $helpText);
        }
    }

    public function test_reset_command_clears_the_session(): void
    {
        Queue::fake();
        $this->fakeFeishuReply();

        $sessions = new SessionManager;
        $sessions->append('feishu_oc_chat_ou_user', ['role' => 'user', 'content' => '早上好']);

        $this->postJson('/webhook/feishu', $this->messagePayload('/reset'))->assertOk();

        $this->assertSame([], $sessions->getMessages('feishu_oc_chat_ou_user'));
        Queue::assertNothingPushed();
    }

    public function test_order_command_dispatches_a_fast_path_job(): void
    {
        Queue::fake();

        $this->postJson('/webhook/feishu', $this->messagePayload('/order A1001'))->assertOk();

        Queue::assertPushed(
            FeishuMessageJob::class,
            fn (FeishuMessageJob $job): bool => $job->command !== null
                && $job->command['tool'] === 'query_order'
                && $job->command['args']['order_id'] === 'A1001',
        );
    }

    public function test_card_action_dispatches_a_query_job(): void
    {
        Queue::fake();

        $payload = [
            'schema' => '2.0',
            'header' => [
                'event_id' => 'evt-card',
                'event_type' => 'card.action.trigger',
                'token' => self::TOKEN,
            ],
            'event' => [
                'operator' => ['open_id' => 'ou_user'],
                'action' => [
                    'value' => ['action' => 'query', 'query' => '查询商品 prod_001 的详情'],
                ],
                'context' => [
                    'open_chat_id' => 'oc_chat',
                    'open_message_id' => 'om_card',
                ],
            ],
        ];

        $this->postJson('/webhook/feishu/card', $payload)
            ->assertOk()
            ->assertJsonPath('toast.type', 'info');

        Queue::assertPushed(
            FeishuMessageJob::class,
            fn (FeishuMessageJob $job): bool => $job->sessionId === 'feishu_oc_chat_ou_user'
                && $job->input === '查询商品 prod_001 的详情',
        );
    }

    public function test_message_webhook_returns_404_in_websocket_mode(): void
    {
        config(['services.feishu.event_mode' => 'websocket']);
        Queue::fake();

        $this->postJson('/webhook/feishu', $this->messagePayload('你好'))->assertNotFound();

        Queue::assertNothingPushed();
    }

    public function test_card_webhook_returns_404_in_websocket_mode(): void
    {
        config(['services.feishu.event_mode' => 'websocket']);

        $this->postJson('/webhook/feishu/card', [])->assertNotFound();
    }

    public function test_invalid_event_mode_returns_404_and_logs_a_warning(): void
    {
        config(['services.feishu.event_mode' => 'WebSocket']);

        Log::shouldReceive('channel')->with('agent')->andReturnSelf();
        Log::shouldReceive('warning')
            ->once()
            ->with('feishu_invalid_event_mode', ['mode' => 'WebSocket']);

        $this->postJson('/webhook/feishu', [])->assertNotFound();
    }

    /**
     * @return array<string, mixed>
     */
    private function messagePayload(string $text, string $eventId = 'evt-1'): array
    {
        return [
            'schema' => '2.0',
            'header' => [
                'event_id' => $eventId,
                'event_type' => 'im.message.receive_v1',
                'token' => self::TOKEN,
            ],
            'event' => [
                'sender' => ['sender_id' => ['open_id' => 'ou_user']],
                'message' => [
                    'message_id' => 'om_msg',
                    'chat_id' => 'oc_chat',
                    'chat_type' => 'group',
                    'message_type' => 'text',
                    'content' => json_encode(['text' => $text], JSON_UNESCAPED_UNICODE),
                ],
            ],
        ];
    }

    private function fakeFeishuReply(): void
    {
        Http::fake([
            '*/open-apis/auth/v3/tenant_access_token/internal' => Http::response([
                'code' => 0,
                'tenant_access_token' => 't-token',
                'expire' => 7200,
            ]),
            '*/open-apis/im/v1/messages/*/reply' => Http::response([
                'code' => 0,
                'data' => ['message_id' => 'om_reply'],
            ]),
        ]);
    }
}
