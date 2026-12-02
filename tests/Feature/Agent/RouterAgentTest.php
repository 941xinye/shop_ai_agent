<?php

namespace Tests\Feature\Agent;

use App\Agent\ContextCompressor;
use App\Agent\Integrations\CurrentStoreManager;
use App\Agent\Integrations\StoreRegistry;
use App\Agent\LLMClient;
use App\Agent\ReactAgent;
use App\Agent\RouterAgent;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use App\Agent\Tools\SearchProductTool;
use App\Agent\UserProfileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RouterAgentTest extends TestCase
{
    use RefreshDatabase;

    private SessionManager $sessions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->sessions = new SessionManager;

        // 为所有测试 session 提前选中默认站点
        $storeManager = new CurrentStoreManager(new StoreRegistry);
        foreach (['router-session', 'shared-session', 'tool-session', 'stream-session', 'fallback-session'] as $session) {
            $storeManager->set($session, 'default');
        }
    }

    public function test_it_routes_to_the_product_advisor_and_dispatches_the_conversation(): void
    {
        $requests = [];

        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request->data();

            if (isset($request['response_format'])) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => '{"agent":"product_advisor","reason":"商品选购咨询"}',
                ]]]]);
            }

            return Http::response(['choices' => [['message' => [
                'role' => 'assistant',
                'content' => '推荐蓝牙耳机，售价 19.95 美元。',
            ]]]]);
        });

        $result = $this->router()->handle('router-session', '有蓝牙耳机吗');

        $this->assertSame('product_advisor', $result['agent']);
        $this->assertSame('商品选购咨询', $result['reason']);
        $this->assertSame('推荐蓝牙耳机，售价 19.95 美元。', $result['answer']);
        $this->assertSame('导购提示词', $requests[1]['messages'][0]['content']);
        $this->assertSame('search_product', $requests[1]['tools'][0]['function']['name']);

        // 所有专职 Agent 共享同一份会话，不再按 Agent 拆分
        $this->assertNotEmpty($this->sessions->getMessages('router-session'));
        $this->assertSame([], $this->sessions->getMessages('router-session:product_advisor'));
    }

    public function test_agents_share_history_and_switch_to_their_own_system_prompt(): void
    {
        $structuredRequests = [];
        $specialistRequests = [];

        Http::fake(function (Request $request) use (&$structuredRequests, &$specialistRequests) {
            $data = $request->data();

            if (isset($data['response_format'])) {
                $structuredRequests[] = $data;
                $agent = count($structuredRequests) === 1 ? 'product_advisor' : 'customer_service';

                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => json_encode(['agent' => $agent, 'reason' => '测试路由'], JSON_UNESCAPED_UNICODE),
                ]]]]);
            }

            $specialistRequests[] = $data;
            $content = count($specialistRequests) === 1
                ? '推荐蓝牙耳机，售价 19.95 美元。'
                : '电子品类签收后 30 天内可退。';

            return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => $content]]]]);
        });

        $router = $this->router();
        $router->handle('shared-session', '有蓝牙耳机吗');
        $second = $router->handle('shared-session', '那退货呢？');

        $this->assertSame('customer_service', $second['agent']);

        $secondRequest = $specialistRequests[1];

        // 第二个 Agent 的请求切换成了自己的 system prompt
        $this->assertSame('客服提示词', $secondRequest['messages'][0]['content']);

        // 共享会话：第二个 Agent 能看到上一轮的提问和回答
        $contents = array_column($secondRequest['messages'], 'content');
        $this->assertContains('有蓝牙耳机吗', $contents);
        $this->assertContains('推荐蓝牙耳机，售价 19.95 美元。', $contents);

        // 路由请求也带上了最近对话
        $routingContext = implode("\n", array_column($structuredRequests[1]['messages'], 'content'));
        $this->assertStringContainsString('有蓝牙耳机吗', $routingContext);
        $this->assertStringContainsString('推荐蓝牙耳机', $routingContext);

        // 会话只有一份
        $this->assertNotEmpty($this->sessions->getMessages('shared-session'));
        $this->assertEmpty($this->sessions->getMessages('shared-session:customer_service'));
    }

    public function test_dispatch_forwards_tool_callbacks(): void
    {
        $calls = 0;

        Http::fake(function (Request $request) use (&$calls) {
            if (isset($request['response_format'])) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => '{"agent":"product_advisor","reason":"商品咨询"}',
                ]]]]);
            }

            $calls++;

            if ($calls === 1) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call-1',
                        'type' => 'function',
                        'function' => ['name' => 'search_product', 'arguments' => '{"keyword":"earbuds"}'],
                    ]],
                ]]]]);
            }

            return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => '找到耳机']]]]);
        });

        $observedTool = null;

        $this->router()->dispatch(
            'tool-session',
            ['agent' => 'product_advisor', 'reason' => '商品咨询'],
            '找耳机',
            null,
            function (string $name, string $arguments, array $result) use (&$observedTool): void {
                $observedTool = [$name, $result];
            },
        );

        $this->assertSame('search_product', $observedTool[0]);
        $this->assertSame(1, $observedTool[1]['count']);
    }

    public function test_dispatch_supports_streaming_tokens(): void
    {
        Http::fake(function (Request $request) {
            if (isset($request['response_format'])) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => '{"agent":"product_advisor","reason":"商品咨询"}',
                ]]]]);
            }

            return Http::response($this->sse([
                ['choices' => [['delta' => ['content' => '推荐']]]],
                ['choices' => [['delta' => ['content' => '蓝牙耳机']]]],
            ]));
        });

        $tokens = [];

        $answer = $this->router()->dispatch(
            'stream-session',
            ['agent' => 'product_advisor', 'reason' => '商品咨询'],
            '有耳机吗',
            function (string $chunk) use (&$tokens): void {
                $tokens[] = $chunk;
            },
        );

        $this->assertSame(['推荐', '蓝牙耳机'], $tokens);
        $this->assertSame('推荐蓝牙耳机', $answer);
    }

    public function test_unknown_route_falls_back_to_customer_service(): void
    {
        Http::fake(function (Request $request) {
            if (isset($request['response_format'])) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => '{"agent":"unknown","reason":"无法判断"}',
                ]]]]);
            }

            return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => '客服已处理']]]]);
        });

        $result = $this->router()->handle('fallback-session', '随便问问');

        $this->assertSame('customer_service', $result['agent']);
        $this->assertSame('客服已处理', $result['answer']);
    }

    private function router(): RouterAgent
    {
        $llm = new LLMClient;
        $compressor = new ContextCompressor;
        $profiles = new UserProfileManager;
        $storeManager = new CurrentStoreManager(new StoreRegistry);
        $tools = new ToolRegistry([new SearchProductTool($storeManager)]);

        return new RouterAgent($llm, $this->sessions, [
            'customer_service' => [
                'name' => '客服 Agent',
                'description' => '售后问题',
                'agent' => new ReactAgent($this->sessions, $compressor, new ToolRegistry, $llm, '客服提示词', $profiles),
            ],
            'product_advisor' => [
                'name' => '商品推荐 Agent',
                'description' => '商品咨询',
                'agent' => new ReactAgent($this->sessions, $compressor, $tools, $llm, '导购提示词', $profiles),
            ],
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $events
     */
    private function sse(array $events): string
    {
        $lines = array_map(fn (array $event): string => 'data: '.json_encode($event), $events);
        $lines[] = 'data: [DONE]';

        return implode("\n\n", $lines)."\n\n";
    }
}
