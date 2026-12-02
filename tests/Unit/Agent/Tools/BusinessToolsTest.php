<?php

namespace Tests\Unit\Agent\Tools;

use App\Agent\Tools\ApplyCouponTool;
use App\Agent\Tools\CalculateShippingTool;
use App\Agent\Tools\GetReturnPolicyTool;
use App\Agent\Tools\QueryLogisticsTool;
use App\Agent\Tools\QueryOrderTool;
use App\Agent\Tools\SearchProductTool;
use Carbon\Carbon;
use Tests\TestCase;

class BusinessToolsTest extends TestCase
{
    public function test_query_order_returns_the_existing_order_data(): void
    {
        $this->requireClass(QueryOrderTool::class);

        $this->assertSame([
            'status' => '已发货',
            'sku' => 'TWS-EARBUD-X',
            'qty' => 2,
            'amount' => 39.9,
        ], (new QueryOrderTool)->execute(['order_id' => 'A1001']));
    }

    public function test_query_logistics_returns_the_existing_tracking_data(): void
    {
        $this->requireClass(QueryLogisticsTool::class);

        $this->assertSame([
            'order_id' => 'A1001',
            'logistics' => '已到达洛杉矶分拨中心，预计 3 天后派送',
        ], (new QueryLogisticsTool)->execute(['order_id' => 'A1001']));
    }

    public function test_return_policy_keeps_unknown_category_behavior(): void
    {
        $this->requireClass(GetReturnPolicyTool::class);

        $this->assertSame([
            'category' => '服饰',
            'policy' => '暂无该品类退货政策',
        ], (new GetReturnPolicyTool)->execute(['category' => '服饰']));
    }

    public function test_product_search_matches_english_aliases_without_exposing_keywords(): void
    {
        $this->requireClass(SearchProductTool::class);

        $this->assertSame([
            'keyword' => 'bluetooth earbuds',
            'count' => 1,
            'products' => [[
                'sku' => 'TWS-EARBUD-X',
                'name' => '真无线蓝牙耳机',
                'category' => '电子',
                'price' => 19.95,
                'stock' => 120,
            ]],
        ], (new SearchProductTool)->execute(['keyword' => 'bluetooth earbuds']));
    }

    public function test_shipping_calculation_uses_the_existing_rate_table(): void
    {
        $this->requireClass(CalculateShippingTool::class);

        $this->assertSame([
            'country' => 'US',
            'weight_kg' => 1.5,
            'shipping_fee' => 9.5,
            'currency' => 'USD',
            'estimated_days' => '7-12',
        ], (new CalculateShippingTool)->execute(['country' => 'us', 'weight_kg' => 1.5]));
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
