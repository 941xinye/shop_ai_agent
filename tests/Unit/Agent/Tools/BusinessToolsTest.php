<?php

namespace Tests\Unit\Agent\Tools;

use App\Agent\Integrations\CurrentStoreManager;
use App\Agent\Integrations\StoreRegistry;
use App\Agent\Tools\ApplyCouponTool;
use App\Agent\Tools\CalculateShippingTool;
use App\Agent\Tools\GetReturnPolicyTool;
use App\Agent\Tools\QueryLogisticsTool;
use App\Agent\Tools\QueryOrderTool;
use App\Agent\Tools\SearchProductTool;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BusinessToolsTest extends TestCase
{
    private const SESSION = 'test-session';

    private CurrentStoreManager $storeManager;

    protected function setUp(): void
    {
        parent::setUp();

        // 注入一个可用于测试的 CurrentStoreManager，并提前选中默认站点
        $this->storeManager = new CurrentStoreManager(new StoreRegistry);
        $this->storeManager->set(self::SESSION, 'default');
    }

    public function test_query_order_returns_the_existing_order_data(): void
    {
        $this->requireClass(QueryOrderTool::class);

        $tool = new QueryOrderTool($this->storeManager);
        $result = $tool->executeWithContext(['order_id' => 'A1001'], self::SESSION);

        $this->assertSame('A1001', $result['id']);
        $this->assertSame('已发货', $result['status']);
        $this->assertSame('TWS-EARBUD-X', $result['items'][0]['sku']);
        $this->assertSame(2, $result['items'][0]['qty']);
        $this->assertSame(39.90, $result['total_amount']);
    }

    public function test_query_logistics_returns_the_existing_tracking_data(): void
    {
        $this->requireClass(QueryLogisticsTool::class);

        $tool = new QueryLogisticsTool($this->storeManager);
        $result = $tool->executeWithContext(['order_id' => 'A1001'], self::SESSION);

        $this->assertSame('A1001', $result['order_id']);
        $this->assertSame('SF1234567890', $result['tracking_number']);
        $this->assertSame('SF Express', $result['carrier']);
        $this->assertSame('已到达洛杉矶分拨中心，预计 3 天后派送', $result['current']);
        $this->assertCount(3, $result['updates']);
    }

    public function test_return_policy_keeps_unknown_category_behavior(): void
    {
        $this->requireClass(GetReturnPolicyTool::class);

        $this->assertSame([
            'category' => '服饰',
            'policy' => '暂无该品类退货政策',
        ], (new GetReturnPolicyTool)->execute(['category' => '服饰']));
    }

    public function test_search_does_not_cache_or_disguise_an_api_error_as_no_matches(): void
    {
        config(['services.store.sites' => [['name' => 'demo', 'driver' => 'woocommerce', 'url' => 'https://shop.test']], 'services.store.cache_enabled' => true]);
        Http::fakeSequence()->push('denied', 403)->push([['id' => 7, 'sku' => 'A']]);
        $stores = new CurrentStoreManager(new StoreRegistry);
        $stores->set(self::SESSION, 'demo');
        $tool = new SearchProductTool($stores);
        $first = $tool->executeWithContext(['keyword' => 'A'], self::SESSION);
        $this->assertArrayHasKey('error', $first);
        $this->assertArrayNotHasKey('count', $first);
        $this->assertSame(1, $tool->executeWithContext(['keyword' => 'A'], self::SESSION)['count']);
        Http::assertSentCount(2);
    }

    public function test_product_search_matches_english_aliases_without_exposing_keywords(): void
    {
        $this->requireClass(SearchProductTool::class);

        $tool = new SearchProductTool($this->storeManager);
        $result = $tool->executeWithContext(['keyword' => 'bluetooth earbuds'], self::SESSION);

        $this->assertSame(1, $result['count']);
        $this->assertSame('TWS-EARBUD-X', $result['products'][0]['sku']);
        $this->assertSame('真无线蓝牙耳机', $result['products'][0]['name']);
        $this->assertSame(19.95, $result['products'][0]['price']);
        $this->assertArrayNotHasKey('keywords', $result['products'][0]);
    }

    public function test_shipping_calculation_uses_the_existing_rate_table(): void
    {
        $this->requireClass(CalculateShippingTool::class);

        $tool = new CalculateShippingTool($this->storeManager);
        $result = $tool->executeWithContext(['country' => 'us', 'weight_kg' => 1.5], self::SESSION);

        $this->assertSame('US', $result['country']);
        $this->assertSame(9.5, $result['shipping_fee']);
        $this->assertSame('USD', $result['currency']);
        $this->assertSame('7-12', $result['estimated_days']);
    }

    public function test_coupon_application_calculates_a_fixed_discount(): void
    {
        $this->requireClass(ApplyCouponTool::class);
        Carbon::setTestNow('2026-12-02');

        try {
            $this->assertSame([
                'valid' => true,
                'code' => 'SAVE5',
                'type' => 'fixed',
                'value' => 5,
                'order_amount' => 40.0,
                'discount' => 5,
                'final_amount' => 35.0,
                'currency' => 'USD',
            ], (new ApplyCouponTool)->execute(['code' => 'save5', 'order_amount' => 40]));
        } finally {
            Carbon::setTestNow();
        }
    }

    private function requireClass(string $class): void
    {
        if (! class_exists($class)) {
            $this->fail("{$class} 尚未实现。");
        }
    }
}
