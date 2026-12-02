<?php

namespace Tests\Feature\Agent;

use App\Agent\Integrations\CurrentStoreManager;
use App\Agent\Integrations\StoreRegistry;
use App\Agent\LLMClient;
use App\Agent\PlannerAgent;
use App\Agent\ToolRegistry;
use App\Agent\Tools\QueryOrderTool;
use App\Agent\Tools\SearchProductTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlannerAgentTest extends TestCase
{
    use RefreshDatabase;

    private CurrentStoreManager $storeManager;

    private const SESSION = 'planner-test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->storeManager = new CurrentStoreManager(new StoreRegistry);
        $this->storeManager->set(self::SESSION, 'default');
    }

    public function test_it_plans_steps_executes_tools_and_summarizes(): void
    {
        $requests = [];
        $stepCalls = 0;

        Http::fake(function (Request $request) use (&$requests, &$stepCalls) {
            $requests[] = $request->data();

            // 第一次是结构化规划请求
            if (isset($request['response_format'])) {
                return Http::response([
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => json_encode([
                                'steps' => [
                                    ['title' => '查询订单', 'instruction' => '查询订单 A1001 的状态'],
                                    ['title' => '搜索商品', 'instruction' => '搜索蓝牙耳机'],
                                    ['title' => '汇总结论', 'instruction' => '汇总订单和商品信息'],
                                ],
                            ], JSON_UNESCAPED_UNICODE),
                        ],
                    ]],
                ]);
            }

            $stepCalls++;

            return match ($stepCalls) {
                1 => Http::response(['choices' => [['message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call-1',
                        'type' => 'function',
                        'function' => ['name' => 'query_order', 'arguments' => '{"order_id":"A1001"}'],
                    ]],
                ]]]]),
                2 => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => '订单 A1001 已发货']]]]),
                3 => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => '找到蓝牙耳机，售价 19.95 美元']]]]),
                4 => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => '订单已发货，耳机有库存']]]]),
                5 => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => '订单 A1001 已发货，蓝牙耳机售价 19.95 美元。']]]]),
            };
        });

        $planner = new PlannerAgent(new LLMClient, new ToolRegistry([
            new QueryOrderTool($this->storeManager),
            new SearchProductTool($this->storeManager),
        ]));

        $observedPlan = null;
        $observedSteps = [];
        $observedTools = [];

        $run = $planner->execute(
            '帮我查订单 A1001 并找一款蓝牙耳机',
            function (array $plan) use (&$observedPlan): void {
                $observedPlan = $plan;
            },
            function (int $index, array $step, string $result) use (&$observedSteps): void {
                $observedSteps[] = [$index, $step['title'], $result];
            },
            function (string $name, string $arguments, array $result) use (&$observedTools): void {
                $observedTools[] = [$name, $arguments, $result];
            },
            self::SESSION,
        );

        $this->assertCount(3, $observedPlan);
        $this->assertSame('查询订单', $observedPlan[0]['title']);
        $this->assertCount(3, $observedSteps);
        $this->assertSame('订单 A1001 已发货', $observedSteps[0][2]);
        $this->assertSame('query_order', $observedTools[0][0]);
        $this->assertSame('已发货', $observedTools[0][2]['status']);
        $this->assertSame('订单 A1001 已发货，蓝牙耳机售价 19.95 美元。', $run['answer']);
        $this->assertCount(6, $requests);
    }

    public function test_it_falls_back_to_a_single_step_when_the_plan_is_invalid(): void
    {
        Http::fake(function (Request $request) {
            if (isset($request['response_format'])) {
                return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => '{"steps":[]}']]]]);
            }

            return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => '直接回答']]]]);
        });

        $planner = new PlannerAgent(new LLMClient, new ToolRegistry);

        $this->assertSame(
            [['title' => '直接回答', 'instruction' => '你好']],
            $planner->plan('你好'),
        );
    }
}
