<?php

namespace Tests\Feature\Agent;

use App\Agent\ContextCompressor;
use App\Agent\CustomerServiceAgent;
use App\Agent\LLMClient;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use App\Agent\UserProfileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CustomerServiceAgentProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_profile_is_injected_into_system_prompt_without_polluting_session(): void
    {
        $profiles = new UserProfileManager;
        $profiles->merge('profile-session', [
            'name' => null,
            'vip_level' => 'V2',
            'preferences' => ['包邮'],
            'facts' => [],
        ]);

        $requestMessages = null;
        Http::fake(function (Request $request) use (&$requestMessages) {
            $requestMessages = $request->data()['messages'];

            return Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => '好的']]],
            ]);
        });

        $sessions = new SessionManager;
        $agent = new CustomerServiceAgent($sessions, new ContextCompressor, new ToolRegistry, new LLMClient, $profiles);
        $agent->chat('profile-session', '有优惠吗');

        $this->assertStringContainsString('用户画像', $requestMessages[0]['content']);
        $this->assertStringContainsString('会员等级=V2', $requestMessages[0]['content']);
        $this->assertStringNotContainsString('用户画像', $sessions->getMessages('profile-session')[0]['content']);
    }

    public function test_profile_is_extracted_before_context_compression(): void
    {
        config()->set('agent.compress_after_rounds', 2);
        config()->set('agent.keep_rounds', 1);

        $sessions = new SessionManager;
        $sessions->append('compress-profile', ['role' => 'system', 'content' => '系统提示']);
        $sessions->append('compress-profile', ['role' => 'user', 'content' => '我是 VIP 用户']);
        $sessions->append('compress-profile', ['role' => 'assistant', 'content' => '已记住']);

        $requests = [];
        Http::fake(function (Request $request) use (&$requests) {
            $data = $request->data();
            $requests[] = $data;

            // 结构化输出请求（提取画像）：返回画像 JSON
            if (isset($data['response_format'])) {
                return Http::response([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => '{"name":null,"vip_level":"V2","preferences":[],"facts":["订单 A1001"]}',
                        ],
                    ]],
                ]);
            }

            return Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => '回答二']]],
            ]);
        });

        $profiles = new UserProfileManager;
        $agent = new CustomerServiceAgent($sessions, new ContextCompressor, new ToolRegistry, new LLMClient, $profiles);

        $this->assertSame('回答二', $agent->chat('compress-profile', '第二问'));
        $this->assertSame('V2', $profiles->get('compress-profile')['vip_level']);
        $this->assertSame(['订单 A1001'], $profiles->get('compress-profile')['facts']);

        // 压缩后早期消息被截掉，但画像仍通过 system prompt 注入
        $lastRequest = end($requests);
        $this->assertStringContainsString('会员等级=V2', $lastRequest['messages'][0]['content']);
        $this->assertNotContains('我是 VIP 用户', array_column($lastRequest['messages'], 'content'));
    }
}
