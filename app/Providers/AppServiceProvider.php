<?php

namespace App\Providers;

use App\Agent\ContextCompressor;
use App\Agent\KnowledgeBase;
use App\Agent\LLMClient;
use App\Agent\ReactAgent;
use App\Agent\RouterAgent;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use App\Agent\Tools\ApplyCouponTool;
use App\Agent\Tools\CalculateShippingTool;
use App\Agent\Tools\GetReturnPolicyTool;
use App\Agent\Tools\QueryLogisticsTool;
use App\Agent\Tools\QueryOrderTool;
use App\Agent\Tools\SearchKnowledgeTool;
use App\Agent\Tools\SearchProductTool;
use App\Agent\UserProfileManager;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            KnowledgeBase::class,
            fn (): KnowledgeBase => new KnowledgeBase(resource_path('knowledge')),
        );

        $this->app->singleton(ToolRegistry::class, fn ($app): ToolRegistry => new ToolRegistry([
            new QueryOrderTool,
            new QueryLogisticsTool,
            new GetReturnPolicyTool,
            new SearchProductTool,
            new CalculateShippingTool,
            new ApplyCouponTool,
            $app->make(SearchKnowledgeTool::class),
        ]));

        $this->app->singleton(RouterAgent::class, function ($app): RouterAgent {
            $llm = $app->make(LLMClient::class);
            $sessions = $app->make(SessionManager::class);
            $compressor = $app->make(ContextCompressor::class);
            $profiles = $app->make(UserProfileManager::class);
            $tools = $app->make(ToolRegistry::class);

            $specialist = fn (string $prompt, ToolRegistry $registry): ReactAgent => new ReactAgent($sessions, $compressor, $registry, $llm, $prompt, $profiles);

            return new RouterAgent($llm, $sessions, [
                'customer_service' => [
                    'name' => '客服 Agent',
                    'description' => '订单查询、物流跟踪、退货政策、优惠券等售后问题',
                    'agent' => $specialist(
                        '你是跨境电商售后客服。只依据工具返回值回答，查不到就直说，不要编造。',
                        $tools->only(['query_order', 'query_logistics', 'get_return_policy', 'apply_coupon', 'search_knowledge']),
                    ),
                ],
                'product_advisor' => [
                    'name' => '商品推荐 Agent',
                    'description' => '商品搜索、选品对比、价格库存、运费与退货政策咨询',
                    'agent' => $specialist(
                        '你是跨境电商导购。根据用户需求搜索商品并做对比，只依据工具返回值，不要编造。',
                        $tools->only(['search_product', 'get_return_policy', 'calculate_shipping', 'search_knowledge']),
                    ),
                ],
                'data_analyst' => [
                    'name' => '数据分析 Agent',
                    'description' => '订单与物流数据统计、状态汇总、异常订单分析',
                    'agent' => $specialist(
                        '你是跨境电商数据分析助手。按用户要求查询订单和物流并做汇总统计，只依据工具返回值，不要推测数据。',
                        $tools->only(['query_order', 'query_logistics']),
                    ),
                ],
                'human_handoff' => [
                    'name' => '转人工',
                    'description' => '投诉、纠纷、情绪激烈或超出自动客服能力的问题',
                    'agent' => $specialist(
                        '你是人工客服转接助手。礼貌说明已为用户转接人工客服，请用户留下订单号和联系方式；不要编造处理结果。',
                        new ToolRegistry,
                    ),
                ],
            ]);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
