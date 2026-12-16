<?php

namespace Tests\Unit\Agent;

use App\Agent\Integrations\CacheStoreProvider;
use App\Agent\Integrations\WooCommerceProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WooCommerceProviderTest extends TestCase
{
    public function test_transient_errors_do_not_poison_product_or_inventory_cache(): void
    {
        $product = ['id' => 18, 'sku' => '018', 'stock_status' => 'instock', 'stock_quantity' => 3];
        Http::fakeSequence()->push('offline', 503)->push($product)->push('offline', 503)->push($product);
        $store = new CacheStoreProvider(new WooCommerceProvider('https://shop.example.com', 'ck', 'cs'), 'store:retry');
        foreach (['getProduct', 'getInventory'] as $method) {
            $this->assertArrayHasKey('error', $store->$method('18'));
            $this->assertSame('018', $store->$method('18')['sku'] ?? null);
            $this->assertSame('018', $store->$method('18')['sku'] ?? null);
        }
        Http::assertSentCount(4);
    }

    public function test_sku_lookup_failure_does_not_silently_cache_a_partial_search(): void
    {
        Http::fakeSequence()->push([['id' => 10, 'sku' => 'other']])->push('offline', 503);
        $result = (new WooCommerceProvider('https://shop.example.com', 'ck', 'cs'))->getProducts(['keyword' => '001']);
        $this->assertArrayHasKey('error', $result);
    }

    public function test_search_prioritizes_an_exact_sku_outside_the_page_and_preserves_leading_zeros(): void
    {
        Http::fakeSequence()->push([['id' => 9, 'sku' => '001-other']])
            ->push([['id' => 52, 'sku' => '001', 'stock_status' => 'instock', 'stock_quantity' => 5]])
            ->push([['id' => 7, 'sku' => 'other'], ['id' => 8, 'sku' => '0', 'stock_status' => 'instock']]);
        $provider = new WooCommerceProvider('https://shop.example.com', 'ck', 'cs');
        $result = $provider->getProducts(['keyword' => '001', 'limit' => 1, 'category' => 42]);
        $this->assertSame(['001'], array_column($result['products'], 'sku'));
        $this->assertSame(5, $result['products'][0]['stock']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sku=001&') && str_contains($r->url(), 'category=42'));
        $result = $provider->getProducts(['keyword' => '0']);
        $this->assertSame(['0', 'other'], array_column($result['products'], 'sku'));
        $this->assertNull($result['products'][0]['stock']);
        Http::assertSentCount(3);
    }

    public function test_numeric_sku_fallback_uses_http_status_even_for_html_errors(): void
    {
        Http::fakeSequence()->push('missing', 404)->push([['id' => 7, 'sku' => '001', 'name' => 'Watch']])->push('denied', 401)->push('down', 500);
        $provider = new WooCommerceProvider('https://shop.example.com', 'ck', 'cs');
        $this->assertSame('7', $provider->getProduct('001')['id']);
        $this->assertSame(401, $provider->getProduct('002')['http_status']);
        $this->assertSame(500, $provider->getProduct('003')['http_status']);
        Http::assertSentCount(4);
    }

    public function test_it_maps_structured_product_fields_for_content_agents(): void
    {
        Http::fake([
            'https://shop.example.com/wp-json/wc/v3/products/123' => Http::response([
                'id' => 123,
                'sku' => 'SKU-123',
                'name' => 'Portable Charger',
                'type' => 'variable',
                'status' => 'publish',
                'permalink' => 'https://shop.example.com/product/portable-charger',
                'description' => '<h2>Power</h2><p>20000mAh &amp; 45W output</p><script>alert(1)</script>',
                'short_description' => '<p>Fast charging</p>',
                'categories' => [
                    ['id' => 1, 'name' => 'Electronics', 'slug' => 'electronics'],
                ],
                'tags' => [
                    ['id' => 2, 'name' => 'USB-C', 'slug' => 'usb-c'],
                    ['id' => 3, 'name' => 'Travel', 'slug' => 'travel'],
                ],
                'price' => '39.90',
                'regular_price' => '49.90',
                'sale_price' => '39.90',
                'on_sale' => true,
                'currency' => 'USD',
                'stock_status' => 'in_stock',
                'stock_quantity' => '12',
                'manage_stock' => true,
                'backorders' => 'no',
                'attributes' => [
                    [
                        'id' => 1,
                        'name' => 'Capacity',
                        'options' => ['10000mAh', '20000mAh'],
                        'visible' => true,
                        'variation' => true,
                    ],
                ],
                'variations' => [456, 457],
                'images' => [
                    ['id' => 10, 'src' => 'https://cdn.example.com/1.jpg', 'alt' => 'front', 'name' => 'front'],
                    ['id' => 11, 'src' => 'https://cdn.example.com/2.jpg', 'alt' => 'back', 'name' => 'back'],
                ],
                'weight' => '0.4',
                'dimensions' => ['length' => '10', 'width' => '5', 'height' => '3'],
                'average_rating' => '4.6',
                'rating_count' => 25,
                'total_sales' => 100,
                'purchase_note' => '<p>Charge fully before use.</p>',
                'date_created' => '2026-01-01T00:00:00',
                'date_modified' => '2026-02-01T00:00:00',
            ], 200),
        ]);

        $provider = new WooCommerceProvider('https://shop.example.com', 'ck', 'cs');
        $product = $provider->getProduct('123');

        $this->assertSame('123', $product['id']);
        $this->assertSame('SKU-123', $product['sku']);
        $this->assertSame('Portable Charger', $product['name']);
        $this->assertSame('Electronics', $product['category']);
        $this->assertSame(39.90, $product['price']);
        $this->assertSame('49.90', $product['regular_price']);
        $this->assertSame('39.90', $product['sale_price']);
        $this->assertTrue($product['on_sale']);
        $this->assertSame('USD', $product['currency']);
        $this->assertSame(12, $product['stock']);
        $this->assertSame('in_stock', $product['stock_status']);
        $this->assertTrue($product['manage_stock']);
        $this->assertSame('no', $product['backorders']);
        $this->assertSame('variable', $product['type']);
        $this->assertSame('publish', $product['status']);
        $this->assertSame('https://shop.example.com/product/portable-charger', $product['permalink']);
        $this->assertSame(['USB-C', 'Travel'], $product['tags']);

        $this->assertSame('<h2>Power</h2><p>20000mAh &amp; 45W output</p><script>alert(1)</script>', $product['description_html']);
        $this->assertSame('Power 20000mAh & 45W output', $product['description_text']);
        $this->assertSame('Power 20000mAh & 45W output', $product['description']);
        $this->assertSame('<p>Fast charging</p>', $product['short_description_html']);
        $this->assertSame('Fast charging', $product['short_description']);

        $this->assertSame([
            [
                'id' => 1,
                'name' => 'Capacity',
                'options' => ['10000mAh', '20000mAh'],
                'visible' => true,
                'variation' => true,
            ],
        ], $product['attributes']);
        $this->assertSame([456, 457], $product['variations']);

        $this->assertCount(2, $product['images']);
        $this->assertSame('https://cdn.example.com/1.jpg', $product['image_url']);
        $this->assertSame('front', $product['images'][0]['alt']);

        $this->assertSame('0.4', $product['weight']);
        $this->assertSame(['length' => '10', 'width' => '5', 'height' => '3'], $product['dimensions']);
        $this->assertSame(4.6, $product['average_rating']);
        $this->assertSame(25, $product['rating_count']);
        $this->assertSame(100, $product['total_sales']);
        $this->assertSame('Charge fully before use.', $product['purchase_note']);
        $this->assertSame('2026-01-01T00:00:00', $product['date_created']);
        $this->assertSame('2026-02-01T00:00:00', $product['date_modified']);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://shop.example.com/wp-json/wc/v3/products/123'
                && $request->method() === 'GET';
        });
    }

    public function test_description_falls_back_to_short_description_when_empty(): void
    {
        Http::fake([
            'https://shop.example.com/wp-json/wc/v3/products/456' => Http::response([
                'id' => 456,
                'name' => 'Short only',
                'description' => '',
                'short_description' => '<p>Short only</p>',
            ], 200),
        ]);

        $provider = new WooCommerceProvider('https://shop.example.com', 'ck', 'cs');
        $product = $provider->getProduct('456');

        $this->assertSame('Short only', $product['description']);
        $this->assertSame('', $product['description_text']);
        $this->assertSame('<p>Short only</p>', $product['short_description_html']);
        $this->assertSame('Short only', $product['short_description']);
    }
}
