<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\CurrentStoreManager;
use App\Agent\Integrations\FeishuCardBuilder;
use App\Agent\Integrations\FeishuClient;
use App\Agent\ServiceDesk;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use App\Jobs\FeishuMessageJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FeishuMessageJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.feishu.app_id' => 'cli_test',
            'services.feishu.app_secret' => 'secret',
            'services.feishu.base_url' => 'https://open.feishu.test',
            'services.store.default' => 'default',
        ]);

        Cache::flush();
    }

    public function test_it_replies_with_the_agent_answer_as_text(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token']);
            }

            if (str_contains($url, '/reply')) {
                return Http::response(['code' => 0, 'data' => ['message_id' => 'om_reply']]);
            }

            if (isset($request['response_format'])) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => '{"agent":"customer_service","reason":"问候","sentiment":"neutral","handoff":false}',
                ]]]]);
            }

            return Http::response([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '您好，我是飞书客服'],
                ]],
            ]);
        });

        $this->job('feishu_oc_test_ou_test', '你好', 'om_msg')->handle(...$this->dependencies());

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), '/messages/om_msg/reply')) {
                return false;
            }

            $content = json_decode((string) $request['content'], true);

            return $request['msg_type'] === 'text'
                && ($content['text'] ?? '') === '您好，我是飞书客服';
        });

        $messages = (new SessionManager)->getMessages('feishu_oc_test_ou_test');

        $this->assertSame('assistant', $messages[2]['role']);
        $this->assertSame('您好，我是飞书客服', $messages[2]['content']);
    }

    public function test_it_replies_with_a_product_card_when_the_agent_searches_products(): void
    {
        $calls = 0;

        Http::fake(function (Request $request) use (&$calls) {
            $url = $request->url();

            if (str_contains($url, 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token']);
            }

            if (str_contains($url, '/reply')) {
                return Http::response(['code' => 0, 'data' => ['message_id' => 'om_reply']]);
            }

            if (isset($request['response_format'])) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => '{"agent":"product_advisor","reason":"商品咨询","sentiment":"neutral","handoff":false}',
                ]]]]);
            }

            $calls++;

            if ($calls === 1) {
                return Http::response([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call-1',
                                'type' => 'function',
                                'function' => ['name' => 'search_product', 'arguments' => '{"keyword":"耳机"}'],
                            ]],
                        ],
                    ]],
                ]);
            }

            return Http::response([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '找到以下商品，供你参考。'],
                ]],
            ]);
        });

        $this->job('feishu_card_session', '有蓝牙耳机吗', 'om_msg')->handle(...$this->dependencies());

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), '/messages/om_msg/reply')) {
                return false;
            }

            if ($request['msg_type'] !== 'interactive') {
                return false;
            }

            $card = json_decode((string) $request['content'], true);

            return is_array($card)
                && ($card['header']['title']['content'] ?? '') === '搜索结果'
                && str_contains((string) ($card['elements'][0]['text']['content'] ?? ''), 'TWS-EARBUD-X');
        });
    }

    public function test_order_command_uses_the_fast_path_without_calling_the_model(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token']);
            }

            return Http::response(['code' => 0, 'data' => ['message_id' => 'om_reply']]);
        });

        $job = new FeishuMessageJob(
            'feishu_command_session',
            '/order A1001',
            'oc_chat',
            'om_msg',
            ['name' => 'order', 'tool' => 'query_order', 'args' => ['order_id' => 'A1001']],
        );

        $job->handle(...$this->dependencies());

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'chat/completions'));

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), '/messages/om_msg/reply')) {
                return false;
            }

            $card = json_decode((string) $request['content'], true);

            return $request['msg_type'] === 'interactive'
                && ($card['header']['title']['content'] ?? '') === '订单 A1001';
        });
    }

    public function test_handoff_replies_with_a_handoff_card(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, 'tenant_access_token')) {
                return Http::response(['code' => 0, 'tenant_access_token' => 't-token']);
            }

            if (str_contains($url, '/reply')) {
                return Http::response(['code' => 0, 'data' => ['message_id' => 'om_reply']]);
            }

            if (isset($request['response_format'])) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => '{"agent":"customer_service","reason":"用户要求人工","sentiment":"angry","handoff":true}',
                ]]]]);
            }

            return Http::response([
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => '已为您转接人工客服'],
                ]],
            ]);
        });

        $this->job('feishu_handoff_session', '我要投诉！', 'om_msg')->handle(...$this->dependencies());

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), '/messages/om_msg/reply')) {
                return false;
            }

            if ($request['msg_type'] !== 'interactive') {
                return false;
            }

            $card = json_decode((string) $request['content'], true);

            return is_array($card)
                && ($card['header']['title']['content'] ?? '') === '已转接人工客服';
        });
    }

    private function job(string $sessionId, string $input, string $messageId): FeishuMessageJob
    {
        return new FeishuMessageJob($sessionId, $input, 'oc_chat', $messageId);
    }

    /**
     * @return array<int, mixed>
     */
    private function dependencies(): array
    {
        return [
            app(ServiceDesk::class),
            app(FeishuClient::class),
            app(FeishuCardBuilder::class),
            app(ToolRegistry::class),
            app(CurrentStoreManager::class),
        ];
    }
}
