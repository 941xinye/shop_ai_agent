<?php

namespace Tests\Feature\Agent;

use App\Agent\SiteClone\PageTypeDetector;
use Tests\TestCase;

class SiteClonePageDetectionTest extends TestCase
{
    public function test_woocommerce_body_classes_are_high_confidence(): void
    {
        $detector = new PageTypeDetector();

        $cases = [
            ['https://shop.example.com/cart/', 'woocommerce woocommerce-cart woocommerce-page', 'cart'],
            ['https://shop.example.com/checkout/', 'woocommerce woocommerce-checkout woocommerce-page', 'checkout'],
            ['https://shop.example.com/my-account/', 'woocommerce woocommerce-account woocommerce-page', 'account'],
            ['https://shop.example.com/product/widget/', 'woocommerce single-product product', 'product'],
            ['https://shop.example.com/product-category/tools/', 'woocommerce archive tax-product_cat', 'category'],
            ['https://shop.example.com/shop/', 'woocommerce archive post-type-archive-product', 'shop'],
            ['https://shop.example.com/?s=shoe', 'woocommerce search search-results', 'search'],
            ['https://shop.example.com/', 'woocommerce home', 'home'],
        ];

        foreach ($cases as [$url, $classes, $expected]) {
            $result = $detector->detect($url, '<html><body class="'.$classes.'"></body></html>');

            $this->assertSame($expected, $result['type'], $url);
            $this->assertSame(0.95, $result['confidence'], $url);
            $this->assertTrue($result['is_woocommerce'], $url);
        }
    }

    public function test_non_woocommerce_store_is_detected_by_dom_features(): void
    {
        $detector = new PageTypeDetector();
        $html = <<<'HTML'
<html><head><title>Widget</title></head><body>
<div class="product-gallery"></div>
<h1 class="product-title">Widget</h1>
<form><button class="single_add_to_cart_button">Add to cart</button></form>
<span class="price">$19</span>
</body></html>
HTML;

        $result = $detector->detect('https://shop.example.com/p/widget', $html);

        $this->assertSame('product', $result['type']);
        $this->assertGreaterThanOrEqual(0.45, $result['confidence']);
        $this->assertFalse($result['is_woocommerce']);
    }

    public function test_unknown_pages_degrade_instead_of_guessing(): void
    {
        $result = (new PageTypeDetector())->detect('https://example.com/random-page', '<html><body><p>Hello</p></body></html>');

        $this->assertSame('unknown', $result['type']);
        $this->assertSame(0.2, $result['confidence']);
    }

    public function test_sample_plan_respects_quotas_and_page_cap(): void
    {
        config(['site_clone.samples' => [
            'home' => 1, 'shop' => 1, 'product' => 2, 'category' => 1, 'cart' => 1,
            'checkout' => 1, 'account' => 1, 'search' => 1, 'content' => 1,
        ]]);

        $candidates = [
            ['url' => 'https://example.com/', 'type' => 'home', 'confidence' => 0.95],
            ['url' => 'https://example.com/p/1', 'type' => 'product', 'confidence' => 0.8],
            ['url' => 'https://example.com/p/2', 'type' => 'product', 'confidence' => 0.8],
            ['url' => 'https://example.com/p/3', 'type' => 'product', 'confidence' => 0.8],
            ['url' => 'https://example.com/c/1', 'type' => 'category', 'confidence' => 0.8],
            ['url' => 'https://example.com/c/2', 'type' => 'category', 'confidence' => 0.8],
            ['url' => 'https://example.com/about', 'type' => 'content', 'confidence' => 0.65],
            ['url' => 'https://example.com/contact', 'type' => 'content', 'confidence' => 0.65],
        ];

        $plan = (new PageTypeDetector())->buildSamplePlan($candidates, 5);

        $this->assertCount(5, $plan);
        $this->assertSame('home', $plan[0]['type']);
        $this->assertSame(2, count(array_filter($plan, static fn (array $item): bool => $item['type'] === 'product')));
        $this->assertSame(1, count(array_filter($plan, static fn (array $item): bool => $item['type'] === 'category')));
        $this->assertSame(1, count(array_filter($plan, static fn (array $item): bool => $item['type'] === 'content')));
    }
}
