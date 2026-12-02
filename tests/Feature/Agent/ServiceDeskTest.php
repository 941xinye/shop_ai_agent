<?php

namespace Tests\Feature\Agent;

use App\Agent\ContextCompressor;
use App\Agent\LLMClient;
use App\Agent\ReactAgent;
use App\Agent\RouterAgent;
use App\Agent\ServiceDesk;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use App\Agent\UserProfileManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ServiceDeskTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_handoff_flag_forces_the_human_handoff_specialist_and_soothes_the_user(): void
    {
        $systemPrompts = [];

        $this->fakeLlm(
            ['agent' => 'customer_service', 'reason' => '用户要求人工', 'sentiment' => 'angry', 'handoff' => true],
            '已为您转接人工客服',
            $systemPrompts,
        );

        $routes = [];
        $handoffs = 0;

        $result = $this->desk()->handle(
            'handoff-session',
            '你们太差了，我要投诉！',
            null,
            null,
            function (array $route) use (&$routes): void {
                $routes[] = $route;
            },
            function () use (&$handoffs): void {
                $handoffs++;
            },
        );

        $this->assertSame('human_handoff', $result['agent']);
        $this->assertTrue($result['handoff']);
        $this->assertSame('angry', $result['sentiment']);
        $this->assertSame(1, $handoffs);
        $this->assertSame('human_handoff', $routes[0]['agent']);

        // 安抚语在正式回答前
        $this->assertStringStartsWith('很抱歉给您带来这么差的体验', $result['answer']);
        $this->assertStringEndsWith('已为您转接人工客服', $result['answer']);

        // 实际执行的是转人工角色
        $this->assertSame('转人工提示词', $systemPrompts[0]);
    }

    public function test_negative_sentiment_prepends_soothing_without_handoff(): void
    {
        $this->fakeLlm(
            ['agent' => 'customer_service', 'reason' => '普通售后', 'sentiment' => 'negative', 'handoff' => false],
            '我帮您查一下订单。',
        );

        $handoffs = 0;

        $result = $this->desk()->handle(
            'negative-session',
            '等了好久都没收到货',
            null,
            null,
            null,
            function () use (&$handoffs): void {
                $handoffs++;
            },
        );

        $this->assertSame('customer_service', $result['agent']);
        $this->assertFalse($result['handoff']);
        $this->assertSame(0, $handoffs);
        $this->assertStringStartsWith('很抱歉让您有这样的感受', $result['answer']);
    }

    public function test_neutral_sentiment_does_not_add_a_soothing_prefix(): void
    {
        $this->fakeLlm(
            ['agent' => 'customer_service', 'reason' => '普通咨询', 'sentiment' => 'neutral', 'handoff' => false],
            'A1001 已发货。',
        );

        $result = $this->desk()->handle('neutral-session', 'A1001 到哪了？');

        $this->assertSame('neutral', $result['sentiment']);
        $this->assertSame('A1001 已发货。', $result['answer']);
    }

    public function test_streaming_emits_the_soothing_text_before_the_answer(): void
    {
        Http::fake(function (Request $request) {
            if (isset($request['response_format'])) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => json_encode([
                        'agent' => 'customer_service',
                        'reason' => '售后咨询',
                        'sentiment' => 'negative',
                        'handoff' => false,
                    ], JSON_UNESCAPED_UNICODE),
                ]]]]);
            }

            return Http::response($this->sse([
                ['choices' => [['delta' => ['content' => '我帮您']]]],
                ['choices' => [['delta' => ['content' => '查一下']]]],
            ]));
        });

        $tokens = [];

        $result = $this->desk()->handle(
            'stream-session',
            '还没发货吗',
            function (string $chunk) use (&$tokens): void {
                $tokens[] = $chunk;
            },
        );

        $this->assertSame('很抱歉让您有这样的感受，我马上帮您处理。', $tokens[0]);
        $this->assertSame($tokens[0].'我帮您查一下', $result['answer']);
    }

    /**
     * @param  array<string, mixed>  $route
     * @param  array<int, string>  $systemPrompts
     */
    private function fakeLlm(array $route, string $answer, array &$systemPrompts = []): void
    {
        Http::fake(function (Request $request) use ($route, $answer, &$systemPrompts) {
            if (isset($request['response_format'])) {
                return Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => json_encode($route, JSON_UNESCAPED_UNICODE),
                ]]]]);
            }

            $systemPrompts[] = (string) ($request['messages'][0]['content'] ?? '');

            return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => $answer]]]]);
        });
    }

    private function desk(): ServiceDesk
    {
        $llm = new LLMClient;
        $sessions = new SessionManager;
        $compressor = new ContextCompressor;
        $profiles = new UserProfileManager;

        return new ServiceDesk(new RouterAgent($llm, $sessions, [
            'customer_service' => [
                'name' => '客服 Agent',
                'description' => '售后问题',
                'agent' => new ReactAgent($sessions, $compressor, new ToolRegistry, $llm, '客服提示词', $profiles),
            ],
            'human_handoff' => [
                'name' => '转人工',
                'description' => '投诉与纠纷',
                'agent' => new ReactAgent($sessions, $compressor, new ToolRegistry, $llm, '转人工提示词', $profiles),
            ],
        ]));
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
