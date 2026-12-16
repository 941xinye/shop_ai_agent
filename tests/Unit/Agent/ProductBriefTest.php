<?php

namespace Tests\Unit\Agent;

use App\Agent\Team\Compliance\ComplianceGuard;
use App\Agent\Team\Contracts\ProductBrief;
use DomainException;
use Tests\TestCase;

class ProductBriefTest extends TestCase
{
    private const PRODUCT = ['name' => 'Watch', 'store' => 'demo', 'sku' => 'A', 'permalink' => '', 'specs' => ['重量 — 50g', '颜色 — 绿', '厚度 — 7mm', '直径 — 35mm']];

    public function test_scope_is_sku_specific_and_does_not_default_from_language(): void
    {
        $brief = ProductBrief::build(self::PRODUCT, ['usage_scope_by_sku' => ['B' => ['daily']]], [], 'en');
        $this->assertFalse($brief['ready_for_downstream']);
        $this->assertSame(['target_market', 'usage_scope_confirmed'], $brief['missing_fields']);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('[UPSTREAM_MISSING]');
        ProductBrief::requireReady($brief);
    }

    public function test_downstream_revalidates_facts_instead_of_trusting_ready_flag(): void
    {
        $brief = ProductBrief::build(self::PRODUCT, ['target_market' => 'UK', 'usage_scope_by_sku' => ['A' => ['daily']]], [], 'en');
        $this->assertTrue($brief['ready_for_downstream']);
        ProductBrief::requireReady($brief);
        $brief['secondary_points'][0] = 'Unsupported claim';
        $this->expectException(DomainException::class);
        ProductBrief::requireReady($brief);
    }

    public function test_authorization_from_another_sku_is_not_inherited(): void
    {
        $brief = ProductBrief::build(self::PRODUCT, ['authorized_brands_by_sku' => ['B' => ['OtherBrand']], 'usage_scope_by_sku' => ['B' => ['diving']]], [], 'en');
        $errors = ComplianceGuard::checkReferences('OtherBrand diving', [], [], $brief);
        $this->assertSame(['BRAND_UNAUTHORIZED', 'SCENE_DROPPED'], $errors);
    }
}
