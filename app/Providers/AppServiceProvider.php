<?php

namespace App\Providers;

use App\Agent\ContextCompressor;
use App\Agent\EnvironmentSetup\BtSiteProvisioner;
use App\Agent\EnvironmentSetup\BtSiteServerRemover;
use App\Agent\EnvironmentSetup\BtSiteTemplateSetter;
use App\Agent\EnvironmentSetup\DnsDomainResolver;
use App\Agent\EnvironmentSetup\DomainResolver;
use App\Agent\EnvironmentSetup\EnvironmentAdapterRegistry;
use App\Agent\EnvironmentSetup\EnvironmentPlanFactory;
use App\Agent\EnvironmentSetup\EnvironmentSitesAgent;
use App\Agent\EnvironmentSetup\HyperVBtAdapter;
use App\Agent\EnvironmentSetup\PlannedEnvironmentExecutor;
use App\Agent\EnvironmentSetup\ProcessRunner;
use App\Agent\EnvironmentSetup\SiteProvisioner;
use App\Agent\EnvironmentSetup\SiteServerRemover;
use App\Agent\EnvironmentSetup\SiteTemplateSetter;
use App\Agent\EnvironmentSetup\SymfonyProcessRunner;
use App\Agent\EnvironmentSetup\TemplateEnvironmentAdapter;
use App\Agent\Integrations\CurrentStoreManager;
use App\Agent\Integrations\StoreRegistry;
use App\Agent\KnowledgeBase;
use App\Agent\LLMClient;
use App\Agent\ReactAgent;
use App\Agent\RouterAgent;
use App\Agent\SessionManager;
use App\Agent\ToolRegistry;
use App\Agent\Tools\ApplyCouponTool;
use App\Agent\Tools\CalculateShippingTool;
use App\Agent\Tools\CheckInventoryTool;
use App\Agent\Tools\GetProductDetailsTool;
use App\Agent\Tools\GetReturnPolicyTool;
use App\Agent\Tools\ListStoresTool;
use App\Agent\Tools\QueryLogisticsTool;
use App\Agent\Tools\QueryOrderTool;
use App\Agent\Tools\SearchKnowledgeTool;
use App\Agent\Tools\SearchProductTool;
use App\Agent\Tools\SwitchStoreTool;
use App\Agent\UserProfileManager;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * 输出格式统一约束：列表/表格里的编号必须用数据自身的 id，而不是顺序序号。
     */
    private const OUTPUT_RULE = '展示工具返回的商品、订单等列表或表格时，编号必须使用该条数据真实的 id 字段值，禁止使用 1、2、3 之类的顺序序号。';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(
            KnowledgeBase::class,
            fn (): KnowledgeBase => new KnowledgeBase(resource_path('knowledge')),
        );

        // --- Phase 5 + 多站点：StoreRegistry + CurrentStoreManager ---
        $this->app->singleton(StoreRegistry::class);
        $this->app->singleton(CurrentStoreManager::class);

        $this->app->bind(ProcessRunner::class, SymfonyProcessRunner::class);

        // 站点删除与创建通过独立接口绑定，测试可替换为不执行远程命令的替身
        $this->app->bind(SiteServerRemover::class, BtSiteServerRemover::class);
        $this->app->bind(DomainResolver::class, DnsDomainResolver::class);
        $this->app->bind(SiteProvisioner::class, BtSiteProvisioner::class);
        $this->app->bind(SiteTemplateSetter::class, BtSiteTemplateSetter::class);

        $this->app->singleton(EnvironmentSitesAgent::class);
        $this->app->singleton(EnvironmentAdapterRegistry::class, function ($app): EnvironmentAdapterRegistry {
            $plans = $app->make(EnvironmentPlanFactory::class);
            $executor = $app->make(PlannedEnvironmentExecutor::class);

            return new EnvironmentAdapterRegistry([
                'hyperv_bt' => $app->make(HyperVBtAdapter::class),
                'bt' => new TemplateEnvironmentAdapter('bt', $plans, $executor),
                'cpanel' => new TemplateEnvironmentAdapter('cpanel', $plans, $executor),
                'windows' => new TemplateEnvironmentAdapter('windows', $plans, $executor),
            ]);
        });

        // ToolRegistry：通过 CurrentStoreManager 感知当前站点
        $this->app->singleton(ToolRegistry::class, function ($app): ToolRegistry {
            $storeManager = $app->make(CurrentStoreManager::class);
            $registry = $app->make(StoreRegistry::class);

            return new ToolRegistry([
                new QueryOrderTool($storeManager),
                new QueryLogisticsTool($storeManager),
                new GetReturnPolicyTool,
                new SearchProductTool($storeManager),
                new CalculateShippingTool($storeManager),
                new ApplyCouponTool,
                new CheckInventoryTool($storeManager),
                new GetProductDetailsTool($storeManager),
                new SwitchStoreTool($storeManager, $registry),
                new ListStoresTool($storeManager, $registry),
                $app->make(SearchKnowledgeTool::class),
            ]);
        });

        $this->app->singleton(RouterAgent::class, function ($app): RouterAgent {
            $llm = $app->make(LLMClient::class);
            $sessions = $app->make(SessionManager::class);
            $compressor = $app->make(ContextCompressor::class);
            $profiles = $app->make(UserProfileManager::class);
            $tools = $app->make(ToolRegistry::class);
            $storeManager = $app->make(CurrentStoreManager::class);

            // 专职 Agent 共享完整工具集（因为 store 切换是 session 级别，路由切换后站点不丢）
            $customerServiceTools = $tools->only(['query_order', 'query_logistics', 'get_return_policy', 'apply_coupon', 'search_knowledge', 'switch_store', 'list_stores']);
            $productAdvisorTools = $tools->only(['search_product', 'get_product_details', 'check_inventory', 'get_return_policy', 'calculate_shipping', 'search_knowledge', 'switch_store', 'list_stores']);
            $dataAnalystTools = $tools->only(['query_order', 'query_logistics', 'switch_store', 'list_stores']);

            $specialist = fn (string $prompt, ToolRegistry $registry): ReactAgent => new ReactAgent(
                $sessions,
                $compressor,
                $registry,
                $llm,
                $prompt,
                $profiles,
                $storeManager,
            );

            return new RouterAgent($llm, $sessions, [
                'customer_service' => [
                    'name' => '客服 Agent',
                    'description' => '订单查询、物流跟踪、退货政策、优惠券等售后问题',
                    'agent' => $specialist(
                        '你是跨境电商售后客服。只依据工具返回值回答，查不到就直说，不要编造。'
                        ."\n\n".'注意：如果用户没有指定站点或未选中站点，订单/商品等查询工具会返回提示，此时请引导用户调用 switch_store 选择站点。'
                        ."\n\n".self::OUTPUT_RULE,
                        $customerServiceTools,
                    ),
                ],
                'product_advisor' => [
                    'name' => '商品推荐 Agent',
                    'description' => '商品搜索、选品对比、价格库存、运费与退货政策咨询',
                    'agent' => $specialist(
                        '你是跨境电商导购。根据用户需求搜索商品并做对比，只依据工具返回值，不要编造。'
                        ."\n\n".'注意：如果用户没有指定站点或未选中站点，商品/运费等查询工具会返回提示，此时请引导用户调用 switch_store 选择站点。'
                        ."\n\n".self::OUTPUT_RULE,
                        $productAdvisorTools,
                    ),
                ],
                'data_analyst' => [
                    'name' => '数据分析 Agent',
                    'description' => '订单与物流数据统计、状态汇总、异常订单分析',
                    'agent' => $specialist(
                        '你是跨境电商数据分析助手。按用户要求查询订单和物流并做汇总统计，只依据工具返回值，不要推测数据。'
                        ."\n\n".'注意：如果用户没有指定站点或未选中站点，订单查询会返回提示，此时请引导用户调用 switch_store 选择站点。'
                        ."\n\n".self::OUTPUT_RULE,
                        $dataAnalystTools,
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
